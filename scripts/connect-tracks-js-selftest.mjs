/**
 * NEXUS Arcade – Browserlogik-Test für Gleiswerk
 * ============================================================================
 * Prüft die Gäste-Bank und die reine JS-Seite ohne Browser:
 *   - 60 Rätsel, 12 je Größe 4–8, eindeutige IDs
 *   - jede Lösung erfüllt die Brettprüfung
 *   - falsche/leere Bretter werden nicht als gelöst erkannt
 *   - Levelgrößen und Seedfunktion sind deterministisch
 *
 * Aufruf: bun scripts/connect-tracks-js-selftest.mjs
 */
import { readFileSync } from 'node:fs';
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

const rootNode = {
  dataset: { gameKey: 'connect-tracks', dailyLevels: '3' },
};

globalThis.window = {
  Platform: { isGuest: true, toast: () => {} },
  CONNECT_TRACKS_GUEST_BANK: [],
};
globalThis.document = {
  querySelector: (selector) => (selector === '.gp-connect-tracks' ? rootNode : null),
  querySelectorAll: () => [],
  getElementById: () => null,
};
globalThis.__CONNECT_TRACKS_TEST__ = true;

await import(pathToFileURL(join(root, 'games', 'connect-tracks', 'bank.js')).href);
await import(pathToFileURL(join(root, 'games', 'connect-tracks', 'game.js')).href);

const T = globalThis.__connectTracksTest;
const bank = globalThis.window.CONNECT_TRACKS_GUEST_BANK;

console.log('\nGäste-Bank');
check(Array.isArray(bank) && bank.length === 60, '60 Gäste-Rätsel geladen', String(bank && bank.length));
const bySize = {};
const ids = new Set();
for (const puzzle of bank) {
  const size = Number(puzzle.size);
  bySize[size] = (bySize[size] || 0) + 1;
  ids.add(Number(puzzle.id));
}
check([4, 5, 6, 7, 8].every((n) => bySize[n] === 12), 'je 12 Rätsel pro Größe 4–8', JSON.stringify(bySize));
check(ids.size === bank.length, 'Rätsel-IDs sind eindeutig', ids.size + '/' + bank.length);

check(!!T, 'Test-Hook der Browserlogik ist verfügbar');
if (!T) {
  console.log('\nFEHLGESCHLAGEN: Test-Hook fehlt.\n');
  process.exit(1);
}

console.log('\nLevelgrößen und Seeds');
check(T.sizeForLevel('easy', 1) === 4, 'Leicht startet bei 4×4');
check(T.sizeForLevel('easy', 17) === 8, 'Leicht endet bei 8×8');
check(T.sizeForLevel('medium', 1) === 5, 'Mittel startet bei 5×5');
check(T.sizeForLevel('medium', 22) === 10, 'Mittel endet bei 10×10');
check(T.sizeForLevel('hard', 1) === 6, 'Schwer startet bei 6×6');
check(T.sizeForLevel('hard', 13) === 12, 'Schwer endet bei 12×12');
check(T.levelSeed(987654, 3) === T.levelSeed(987654, 3), 'gleicher Seed und Level sind deterministisch');
check(T.levelSeed(987654, 3) !== T.levelSeed(987654, 4), 'verschiedene Level liefern verschiedene Seeds');

console.log('\nLösungsprüfung');
let valid = 0;
let rejected = 0;
for (const puzzle of bank) {
  const board = {};
  for (const key of Object.keys(puzzle.solution || {})) {
    const cell = Number(key);
    if (!(puzzle.givens || []).some((g) => Number(g.cell) === cell)) {
      board[cell] = Number(puzzle.solution[key]);
    }
  }
  T.applyPuzzle(puzzle, board, puzzle.solution);
  if (T.localSolved()) valid++;

  // Ein um ein Feld gekürztes Brett darf nicht als gelöst gelten.
  const nonGiven = Object.keys(board);
  if (nonGiven.length) {
    const broken = { ...board };
    delete broken[Number(nonGiven[0])];
    T.applyPuzzle(puzzle, broken, puzzle.solution);
    if (!T.localSolved()) rejected++;
  }

  // Ein zusätzliches Gleis außerhalb der Lösung ist ebenfalls falsch.
  const outside = Array.from({ length: Number(puzzle.size) ** 2 }, (_, i) => i)
    .find((cell) => !(cell in (puzzle.solution || {})) && !(puzzle.givens || []).some((g) => Number(g.cell) === cell));
  if (outside !== undefined) {
    T.applyPuzzle(puzzle, { ...board, [outside]: 5 }, puzzle.solution);
    if (!T.localSolved()) rejected++;
  }
}
check(valid === bank.length, 'alle 60 Lösungen werden erkannt', valid + '/' + bank.length);
check(rejected === bank.length * 2, 'unvollständige und überzählige Bretter werden abgelehnt', rejected + '/' + bank.length * 2);

console.log('\nFormen und Ziehen');
check(T.nextShape(0) === 3 && T.nextShape(3) === 6 && T.nextShape(6) === 12, 'leer → NE → ES → SW');
check(T.nextShape(12) === 9 && T.nextShape(9) === 5 && T.nextShape(5) === 10, 'SW → WN → NS → EW');
check(T.nextShape(10) === 0, 'EW → leer');
check(T.nextShape(999) === 3, 'unbekannte Form beginnt bei NE');
T.state.size = 5;
{
  const straight = T.dragStep(4, 3, 9);
  check(straight.fromMask === 12 && straight.toMask === 2, 'Zug von unten nach Westen ergibt eine Kurve, keine Gerade', JSON.stringify(straight));
  const bend = T.dragStep(7, 12, 6);
  check(bend.fromMask === 12 && bend.toMask === 1, 'Biegung West→Süd schreibt beide Anschlüsse ins Feld', JSON.stringify(bend));
  const start = T.dragStep(0, 1, -1);
  check(start.fromMask === 2 && start.toMask === 8, 'erster Zug setzt Start- und Zielöffnung', JSON.stringify(start));
}

console.log('\nGäste-Zugprüfung');
{
  const puzzle = bank[0];
  const wrong = Array.from({ length: Number(puzzle.size) ** 2 }, (_, i) => i)
    .find((cell) => !(String(cell) in (puzzle.solution || {})));
  T.applyPuzzle(puzzle, {}, puzzle.solution);
  T.localMove('set', [{ cell: wrong, mask: 5 }], {}, 3);
  check(T.state.hearts === 2, 'falsches Feld kostet ein Herz', String(T.state.hearts));
  check(T.state.board[wrong] === undefined, 'falsches Feld bleibt nicht auf dem Brett');
  check(T.state.levelMistakes === 1 && T.state.totalMistakes === 1, 'Fehler wird gezählt');

  const solutionCell = Object.keys(puzzle.solution || {})
    .map(Number)
    .find((cell) => !(puzzle.givens || []).some((g) => Number(g.cell) === cell));
  T.localMove('set', [{ cell: solutionCell, mask: Number(puzzle.solution[solutionCell]) }], {}, 2);
  check(T.state.board[solutionCell] === Number(puzzle.solution[solutionCell]), 'richtiges Gleis wird übernommen');
  T.localMove('reset', [], {}, 2);
  check(T.state.hearts === 3 && Object.keys(T.state.board).length === 0, 'Reset füllt Herzen und leert das Brett');
}

console.log('');
if (failures > 0) {
  console.log(`FEHLGESCHLAGEN: ${failures} von ${checks} Prüfungen.`);
  process.exit(1);
}
console.log(`Alle ${checks} Prüfungen bestanden.`);
