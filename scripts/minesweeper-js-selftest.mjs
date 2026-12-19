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
 *   - Hinweis-Beschriftung (3 frei, dann Marken, sonst kaufen) und
 *     Gast-Hinweis öffnet das erste verdeckte sichere Feld
 *   - tokenlose lokale Runde nutzt lokale freie Hinweise
 *   - während einer laufenden Hinweis-Anfrage bleibt das Brett gesperrt
 *   - ein Hinweis auf dem letzten sicheren Feld beendet die Runde als Sieg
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

globalThis.window = {
  location: { href: '' },
  Platform: {
    isGuest: true,
    post: async () => ({ ok: false }),
    submitResult: async () => null,
    saveGame: async () => true,
    loadGame: async () => null,
    clearSave: async () => {},
    toast: () => {},
    url: (path) => '/' + path,
    formatTime: (s) => {
      s = Math.max(0, Math.floor(s));
      const m = Math.floor(s / 60), ss = String(s % 60).padStart(2, '0');
      return m + ':' + ss;
    },
  },
};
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
  S.hintsUsed = 0;
  S.paidHints = 0;
  S.hintMarks = 0;
  S.hintPending = false;
  S.hintCell = -1;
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

console.log('\nHinweis-Beschriftung');

reset();
check(T.hintLabel() === 'Hinweis (3)', 'Frische Runde zeigt 3 freie Hinweise', T.hintLabel());
S.hintsUsed = 2;
check(T.hintLabel() === 'Hinweis (1)', 'Nach zwei freien Hinweisen bleibt einer', T.hintLabel());
S.hintsUsed = 3;
S.hintMarks = 2;
check(T.hintLabel() === 'Tipp (2)', 'Danach zählt der Markenvorrat', T.hintLabel());
S.hintMarks = 0;
check(T.hintLabel() === 'Tipp kaufen', 'Ohne Marken führt der Knopf zum Kauf', T.hintLabel());
T.applyHintMeta({ free_hints_used: 3, paid_hints: 1, hints_left: 4 });
check(S.hintsUsed === 3 && S.paidHints === 1 && S.hintMarks === 4, 'Serverzähler werden übernommen');
T.applyHintMeta({ free_hints_used: 99, hints_left: -5 });
check(S.hintsUsed === 3 && S.hintMarks === 0, 'Serverzähler werden begrenzt');

console.log('\nGast-Hinweis');

reset();
S.board = {
  difficulty: 'medium', rows: 3, cols: 3, mines: 2, safe_total: 99,
  numbers: new Array(9).fill(1), mine_map: [1, 0, 0, 0, 1, 0, 0, 0, 0],
};
S.cells = S.board.mine_map.map((mine, i) => ({ mine: !!mine, adj: 1, open: false, flag: i === 2 }));
S.flags = [2];
S.phase = 'running';
S.startedAt = Date.now();
await T.useHint();
check(S.hintsUsed === 1, 'Gast-Hinweis zählt lokal', String(S.hintsUsed));
check(S.cells[1].open === true && S.cells[2].open === false, 'Gast-Hinweis öffnet erstes verdecktes sicheres Feld (nicht Fahne/Mine)');
check(S.mineHit === -1 && S.revealed.includes(1), 'Gast-Hinweis löst keine Mine aus');
S.hintsUsed = 3;
const guestOpenBefore = S.revealed.length;
globalThis.window.location.href = '';
await T.useHint();
check(S.hintsUsed === 3 && S.revealed.length === guestOpenBefore, 'Gast ohne freie Hinweise deckt nichts weiter auf');
check(globalThis.window.location.href === '/shop.php?tab=hints', 'Gast ohne freie Hinweise wird zum Tipp-Shop geleitet', globalThis.window.location.href);

console.log('\nLokale Runde ohne Token');

reset();
window.Platform.isGuest = false;
S.token = null;
S.phase = 'running';
S.startedAt = Date.now();
S.revealed = [];
S.flags = [];
await T.useHint();
check(S.hintsUsed === 1 && S.cells[0].open === true, 'Tokenlose lokale Runde öffnet mit freiem Hinweis ein sicheres Feld');
S.hintsUsed = 3;
window.location.href = '';
await T.useHint();
check(S.hintsUsed === 3 && window.location.href === '/shop.php?tab=hints', 'Tokenlose Runde ohne freie Hinweise führt zum Tipp-Shop');
window.Platform.isGuest = true;

console.log('\nHinweis ausstehend');

reset();
S.hintPending = true;
T.tapCell(0, 1);
check(!isOpen(0) && !isFlagged(0), 'Während der Hinweis-Anfrage ändert ein Tipp nichts');
T.onCellClick(3, { detail: 1 });
T.reveal(3);
check(!isOpen(3), 'Während der Hinweis-Anfrage deckt weder Klick noch reveal auf');
T.toggleFlag(4);
check(!isFlagged(4), 'Während der Hinweis-Anfrage setzt toggleFlag keine Fahne');
T.chord(0);
check(!isOpen(0), 'Während der Hinweis-Anfrage chordet nichts');
S.hintPending = false;
T.reveal(3);
check(isOpen(3), 'Nach der Antwort ist das Brett wieder bedienbar');

console.log('\nSieg durch Gast-Hinweis');

reset();
S.board = {
  difficulty: 'easy', rows: 1, cols: 2, mines: 1, safe_total: 1,
  numbers: [0, 0], mine_map: [1, 0],
};
S.cells = S.board.mine_map.map((mine) => ({ mine: !!mine, adj: 0, open: false, flag: false }));
S.flags = [];
S.revealed = [];
S.phase = 'running';
S.mineHit = -1;
S.hintsUsed = 0;
S.hintMarks = 0;
S.token = null;
await T.useHint();
check(S.phase === 'over' && S.cells[1].open === true, 'Hinweis auf dem letzten sicheren Feld beendet die Runde als Sieg', S.phase);

console.log('\nQuellprüfung');

const source = readFileSync(join(root, 'games', 'minesweeper', 'game.js'), 'utf8');
check(source.includes('nexus_minesweeper_controls'), 'Steuerungswahl nutzt localStorage');
check(source.includes('clearTapTracking'), 'Doppeltipp-Zustand wird zentral zurückgesetzt');
check(source.includes('/minesweeper-hint.php'), 'Hinweis nutzt die Server-API');
check(source.includes('Tipp kaufen'), 'Knopf kennt den Kauf-Zustand');
check(source.includes('Tipp-Hilfe: Bezahlte Hinweise'), 'Ergebnis nennt die Tipp-Hilfe und ihren Ausschluss von der Bestzeit');
check(source.includes('shop.php?tab=hints'), 'Kauf-Zustand führt zum Tipp-Shop');

if (failures > 0) {
  console.log('\n' + failures + ' von ' + checks + ' Prüfungen fehlgeschlagen.\n');
  process.exit(1);
}
console.log('\nAlle ' + checks + ' Prüfungen bestanden.\n');
