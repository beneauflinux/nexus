/**
 * NEXUS Arcade – Browserlogik-Test für Spiele-Einstellungen
 * ============================================================================
 * Prüft ohne Browser und ohne Server:
 *   - Gast-Speicher (localStorage) für Schnellstart und Animationen
 *   - Auflösen von Standard und Spiel-Ausnahme
 *   - motionMs() mit und ohne „Animationen kürzen“
 *   - Schnellstart-Entscheidung (daily, ohne Hauptaktion, aus)
 *   - Abbrechen eines geplanten Schnellstarts
 *
 * Aufruf: bun scripts/game-settings-js-selftest.mjs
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
const htmlClasses = new Set();

function makeElement(tag = 'div') {
  const el = {
    tagName: String(tag).toUpperCase(),
    className: '',
    innerHTML: '',
    textContent: '',
    hidden: false,
    disabled: false,
    dataset: {},
    children: [],
    removed: false,
    parentNode: null,
    setAttribute() {},
    removeAttribute() {},
    appendChild(child) { child.parentNode = el; el.children.push(child); return child; },
    remove() { el.removed = true; if (el.parentNode) el.parentNode.children = el.parentNode.children.filter((c) => c !== el); },
    querySelector() { return makeElement('span'); },
    querySelectorAll() { return []; },
    addEventListener() {},
    removeEventListener() {},
    contains() { return false; },
    focus() {},
    closest() { return null; },
    classList: {
      add() {}, remove() {}, toggle() {}, contains() { return false; },
    },
  };
  return el;
}

const userScript = {
  textContent: '',
};
const body = makeElement('body');

globalThis.window = globalThis;
globalThis.navigator = { userAgent: '', maxTouchPoints: 0 };
globalThis.location = {
  pathname: '/games/tic-tac-toe/',
  search: '',
  hostname: '127.0.0.1',
  protocol: 'http:',
  href: 'http://127.0.0.1/games/tic-tac-toe/',
};
globalThis.localStorage = {
  getItem: (key) => (storage.has(key) ? storage.get(key) : null),
  setItem: (key, value) => { storage.set(key, String(value)); },
  removeItem: (key) => { storage.delete(key); },
  clear: () => storage.clear(),
};
globalThis.document = {
  readyState: 'loading',
  body,
  activeElement: null,
  documentElement: {
    getAttribute: (name) => (name === 'data-game-key' ? 'tic-tac-toe' : null),
    classList: {
      add: (name) => htmlClasses.add(name),
      remove: (name) => htmlClasses.delete(name),
      toggle: (name, force) => {
        if (force) htmlClasses.add(name); else htmlClasses.delete(name);
      },
      contains: (name) => htmlClasses.has(name),
    },
  },
  getElementById: (id) => (id === 'platform-user' && userScript.textContent ? userScript : null),
  querySelector: () => null,
  querySelectorAll: () => [],
  createElement: (tag) => makeElement(tag),
  addEventListener: () => {},
  removeEventListener: () => {},
  contains: () => false,
};
globalThis.requestAnimationFrame = (fn) => setTimeout(fn, 0);
globalThis.fetch = async () => ({ json: async () => ({ ok: false }) });
globalThis.HTMLElement = class {};

const platformUrl = pathToFileURL(join(root, 'assets', 'js', 'platform.js')).href;

// ---------------------------------------------------------------- Gast
await import(platformUrl + '?guest');
const guest = globalThis.Platform;

check(!!guest, 'Platform ist geladen (Gast)');
check(guest.gameKey === 'tic-tac-toe', 'Aktuelles Spiel kommt aus data-game-key');
check(guest.isGuest === true, 'Gast wird erkannt');
check(guest.quickStart('tic-tac-toe') === false, 'Schnellstart ist standardmäßig aus');
check(guest.reduceMotion('tic-tac-toe') === false, 'Animationen sind standardmäßig normal');
check(guest.motionMs('tic-tac-toe', 400, 100) === 400, 'motionMs liefert ohne Kürzung den Normalwert');

let res = await guest.setGameSetting('tic-tac-toe', 'quick_start', true);
check(res.ok === true && guest.quickStart('tic-tac-toe') === true,
  'Gast speichert Schnellstart');
check((storage.get('nexus_game_settings_v1') || '').includes('"quick_start":true'),
  'Gast-Auswahl liegt in localStorage');

res = await guest.setGameSetting('tic-tac-toe', 'reduce_motion', true);
check(res.ok === true && guest.reduceMotion('tic-tac-toe') === true,
  'Gast speichert Animationen kürzen');
check(htmlClasses.has('reduce-motion'), 'Klasse reduce-motion wird sofort gesetzt');
check(guest.motionMs('tic-tac-toe', 400, 100) === 100,
  'motionMs nutzt die kurze Zeit');
check(guest.motionMs('tic-tac-toe', 400) === 100,
  'motionMs deckelt die Standardkürzung auf 120 ms');

check(guest.calmMode() === false, 'Ruhiger Modus ist als Gast standardmäßig aus');
check(guest.setCalmMode(true) === true, 'Gast schaltet den ruhigen Modus lokal ein');
check(guest.calmMode() === true && htmlClasses.has('calm-mode')
  && storage.get('nexus_calm_mode_v1') === '1',
  'Gast-Auswahl setzt calm-mode und liegt in localStorage');
check(guest.setCalmMode(false) === true && guest.calmMode() === false
  && !htmlClasses.has('calm-mode') && !storage.has('nexus_calm_mode_v1'),
  'Gast schaltet den ruhigen Modus wieder aus');

res = await guest.setGameSetting('tic-tac-toe', 'quick_start', null);
check(res.ok === true && guest.quickStart('tic-tac-toe') === false,
  'Zurücksetzen erbt wieder den Standard');
check(!(storage.get('nexus_game_settings_v1') || '').includes('"quick_start":true'),
  'Zurücksetzen entfernt die Gast-Ausnahme');

res = await guest.setGameSetting('unknown game!', 'quick_start', true);
check(res.ok === false, 'Ungültiger Spielschlüssel wird abgelehnt');

// ---------------------------------------------------------------- Konto
storage.clear();
htmlClasses.clear();
userScript.textContent = JSON.stringify({
  id: 7,
  username: 'Test',
  avatar: '',
  points: 0,
  level: 1,
  autostart: true,
  gameSettings: {
    defaults: { quick_start: false, reduce_motion: true },
    overrides: { 'tic-tac-toe': { quick_start: true, reduce_motion: null } },
    effective: { quick_start: true, reduce_motion: true },
  },
});

// Bun cacht ES-Module anhand des Pfads. Für das Konto wird dieselbe Datei
// deshalb noch einmal in einem eigenen Funktionsbereich ausgeführt.
new Function(readFileSync(join(root, 'assets', 'js', 'platform.js'), 'utf8'))();
const account = globalThis.Platform;
check(account.isGuest === false, 'Konto wird aus platform-user gelesen');
check(account.getGameSettingDefault('reduce_motion') === true,
  'Globaler Standard kommt aus dem Konto');
check(account.quickStart('tic-tac-toe') === true,
  'Spiel-Ausnahme überschreibt den globalen Standard');
check(account.reduceMotion('tic-tac-toe') === true,
  'NULL in der Spiel-Ausnahme erbt den globalen Standard');
check(account.quickStart('sudoku') === false,
  'Andere Spiele nutzen den globalen Standard');
check(htmlClasses.has('reduce-motion'),
  'Gespeicherte Kürzung wird beim Laden sofort angewendet');
check(account.setCalmMode(true) === false && !htmlClasses.has('calm-mode'),
  'Konto ändert den ruhigen Modus nicht lokal (serverseitige Klasse)');

globalThis.__GAME_RESULT_TEST__ = true;
await import(pathToFileURL(join(root, 'assets', 'js', 'game-result.js')).href + '?settings-test');
const Result = globalThis.GameResult;
const T = Result && Result.__test;

check(!!T, 'Test-Hook des Ergebnis-Hubs ist verfügbar');
if (T) {
  const primary = { label: 'Nächste Runde', variant: 'primary', onClick() {} };
  check(T.quickStartAllowed({ gameKey: 'tic-tac-toe', quickStart: true, actions: [primary] }) === true,
    'Schnellstart ist erlaubt, wenn Einstellung und Hauptaktion stimmen');
  check(T.quickStartAllowed({ gameKey: 'tic-tac-toe', quickStart: true, daily: true, actions: [primary] }) === false,
    'Tages-Challenge löst keinen Schnellstart aus');
  check(T.quickStartAllowed({ gameKey: 'tic-tac-toe', quickStart: true, actions: [] }) === false,
    'Ohne Hauptaktion gibt es keinen Schnellstart');
  check(T.quickStartAllowed({ gameKey: 'sudoku', quickStart: true, actions: [primary] }) === false,
    'Ausgeschaltete Einstellung verhindert den Schnellstart');

  let called = 0;
  const started = T.quickNext({
    gameKey: 'tic-tac-toe',
    title: 'Sieg!',
    quickStartDelay: 10,
    action: () => { called++; },
  });
  check(started === true, 'quickNext merkt die nächste Runde vor');
  Result.hide();
  await new Promise((resolve) => setTimeout(resolve, 30));
  check(called === 0, 'hide() bricht den geplanten Schnellstart ab');

  let second = 0;
  check(T.quickNext({
    gameKey: 'tic-tac-toe',
    daily: true,
    title: 'Tages-Challenge',
    action: () => { second++; },
  }) === false, 'quickNext ignoriert Tages-Challenges');
  await new Promise((resolve) => setTimeout(resolve, 20));
  check(second === 0, 'Tages-Challenge startet keine Runde automatisch');
}

// ---------------------------------------------------------------- Ergebnis
console.log('');
if (failures > 0) {
  console.log(`${failures} von ${checks} Prüfungen fehlgeschlagen.`);
  process.exit(1);
}
console.log(`Alle ${checks} Prüfungen bestanden.`);
