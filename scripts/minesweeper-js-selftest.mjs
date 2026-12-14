/**
 * NEXUS Arcade – Browserlogik-Test für Minesweeper
 * ============================================================================
 * Prüft die Steuerungswahl ohne Browser und ohne Server:
 *   - Einzel-Tipp setzt und entfernt Fahnen sofort
 *   - zweiter Tipp auf dasselbe Feld deckt auf
 *   - Doppeltipp auf eine gesetzte Fahne deckt auf
 *   - Tipp auf ein offenes Feld beendet die Doppeltipp-Folge
 *   - detail >= 2 allein deckt kein fremdes Feld auf
 *   - applyControls() lässt den Fahnenmodus unangetastet
 *   - die Wahl wird in localStorage gespeichert und gelesen
 *
 * Aufruf: bun scripts/minesweeper-js-selftest.mjs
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

const storage = new Map();
Object.defineProperty(globalThis, 'localStorage', {
  configurable: true,
  value: {
    getItem: (key) => (storage.has(key) ? storage.get(key) : null),
    setItem: (key, value) => { storage.set(key, String(value)); },
  },
});

const rootNode = {
  dataset: {},
  getAttribute: () => null,
  querySelectorAll: () => [],
};

globalThis.window = {};
globalThis.document = {
  querySelector: (selector) => (selector === '.gp-minesweeper' ? rootNode : null),
  querySelectorAll: () => [],
  getElementById: () => null,
  addEventListener: () => {},
};
globalThis.__MINESWEEPER_TEST__ = true;

await import(pathToFileURL(join(root, 'games', 'minesweeper', 'game.js')).href);

const T = globalThis.__minesweeperTest;
check(!!T, 'Test-Hook der Browserlogik ist verfügbar');
if (!T) {
  console.log('\nFEHLGESCHLAGEN: Test-Hook fehlt.\n');
  process.exit(1);
}

const S = T.state;

function reset(flags = []) {
  S.phase = 'running';
  S.diff = 'medium';
  S.controlMode = 'tap-flag';
  S.flagMode = false;
  S.board = {
    difficulty: 'medium',
    rows: 3,
    cols: 3,
    mines: 4,
    safe_total: 99,
    numbers: new Array(9).fill(1),
    mine_map: new Array(9).fill(0),
  };
  S.cells = Array.from({ length: 9 }, (_, index) => ({
    mine: false,
    adj: 1,
    open: false,
    flag: flags.includes(index),
  }));
  S.flags = flags.slice();
  S.revealed = [];
  S.mineHit = -1;
  S.showMines = false;
  S.submitted = false;
  S.tapIndex = -1;
  S.tapAt = 0;
  S.tapAddedFlag = false;
  S.openTapIndex = -1;
  S.openTapAt = 0;
}

function isFlagged(index) {
  return S.cells[index].flag === true;
}

function isOpen(index) {
  return S.cells[index].open === true;
}

console.log('\nSteuerung speichern');

storage.set('nexus_minesweeper_controls', 'tap-flag');
T.loadControls();
check(S.controlMode === 'tap-flag', 'Gespeicherter Modus wird geladen', S.controlMode);
storage.set('nexus_minesweeper_controls', 'unbekannt');
T.loadControls();
check(S.controlMode === 'tap-flag', 'Unbekannter Wert ändert den Modus nicht', S.controlMode);
S.controlMode = 'flag-mode';
T.storeControls();
check(storage.get('nexus_minesweeper_controls') === 'flag-mode', 'Modus wird in localStorage gespeichert');

console.log('\nEinzel-Tipp setzt Fahne');

reset();
T.tapCell(0, 1);
check(isFlagged(0), 'Erster Tipp setzt die Fahne sofort');
check(!isOpen(0), 'Das Feld bleibt verdeckt');
check(S.flags.length === 1 && S.flags[0] === 0, 'Fahnenliste enthält das Feld');

console.log('\nZweiter Tipp deckt auf');

T.tapCell(0, 1);
check(isOpen(0), 'Zweiter Tipp auf dasselbe Feld deckt auf');
check(!isFlagged(0), 'Die Fahne wird dabei entfernt');
check(S.flags.length === 0, 'Fahnenliste ist wieder leer');

console.log('\nDoppeltipp auf eine gesetzte Fahne');

reset([1]);
T.tapCell(1, 1);
check(!isFlagged(1), 'Erster Tipp entfernt die vorhandene Fahne');
T.tapCell(1, 1);
check(isOpen(1), 'Zweiter Tipp deckt das Feld auf');

console.log('\nTipp auf ein offenes Feld');

reset();
T.tapCell(0, 1);
check(isFlagged(0), 'Verdecktes Feld ist markiert');
S.cells[8].open = true;
T.tapCell(8, 1);
T.tapCell(0, 1);
check(!isOpen(0), 'Der spätere Tipp deckt nicht auf');
check(!isFlagged(0), 'Er gilt als neuer Einzel-Tipp und entfernt die Fahne');

console.log('\nDoppeltipp-Fenster');

reset();
T.tapCell(3, 1);
S.tapAt = Date.now() - 1000;
T.tapCell(3, 1);
check(!isOpen(3), 'Nach abgelaufenem Fenster wird nicht aufgedeckt');
check(!isFlagged(3), 'Der zweite Tipp entfernt nur die Fahne');
T.tapCell(2, 2);
check(isFlagged(2) && !isOpen(2), 'detail >= 2 allein deckt kein fremdes Feld auf');

console.log('\nModuswechsel');

reset();
S.flagMode = true;
S.controlMode = 'flag-mode';
T.applyControls();
S.controlMode = 'tap-flag';
T.applyControls();
check(S.flagMode === true, 'Fahnenmodus bleibt beim Wechsel in den Tipp-Modus erhalten');
S.controlMode = 'flag-mode';
T.applyControls();
check(S.flagMode === true, 'Fahnenmodus bleibt beim Zurückwechseln erhalten');
check(T.isTapFlag() === false, 'flag-mode ist der klassische Modus');

console.log('\nQuellprüfung');

const source = readFileSync(join(root, 'games', 'minesweeper', 'game.js'), 'utf8');
check(source.includes('nexus_minesweeper_controls'), 'Steuerungswahl nutzt localStorage');
check(source.includes('clearTapTracking'), 'Doppeltipp-Zustand wird zentral zurückgesetzt');

if (failures > 0) {
  console.log('\n' + failures + ' von ' + checks + ' Prüfungen fehlgeschlagen.\n');
  process.exit(1);
}
console.log('\nAlle ' + checks + ' Prüfungen bestanden.\n');
