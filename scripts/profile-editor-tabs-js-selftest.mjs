/**
 * NEXUS Arcade – Browserlogik-Test für die Reiter im Profil-Editor
 * ============================================================================
 * Prüft ohne Browser und ohne Server die reinen Regeln des Skripts
 * assets/js/profile-editor-tabs.js:
 *   - nur „look“, „vitrine“ und „konto“ sind gültige Reiter, sonst „look“,
 *   - Pfeiltasten wechseln vor und zurück und laufen an den Enden im Kreis,
 *   - Sprungziele (z. B. #trophy-vitrine) ordnen sich dem richtigen Reiter zu,
 *   - Editor-URLs tragen ?edit=1&tab=… und optional ein Sprungziel.
 *
 * Aufruf: bun scripts/profile-editor-tabs-js-selftest.mjs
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
  readyState: 'complete',
  addEventListener() {},
  getElementById() { return null; },
  querySelector() { return null; },
  querySelectorAll() { return []; },
};
await import(pathToFileURL(join(root, 'assets', 'js', 'profile-editor-tabs.js')).href);
const tabs = globalThis.NexusProfileTabs;
check(!!tabs && typeof tabs.resolveTab === 'function' && typeof tabs.stepTab === 'function'
  && typeof tabs.tabFromHash === 'function' && typeof tabs.editorUrl === 'function'
  && typeof tabs.active === 'function',
  'Skript stellt resolveTab, stepTab, tabFromHash, editorUrl und active bereit');

const eq = (value, expected) => JSON.stringify(value) === JSON.stringify(expected);

// ---------------------------------------------------------------- Reiter-Schlüssel
check(tabs.resolveTab('look') === 'look', '„look“ bleibt „look“');
check(tabs.resolveTab('vitrine') === 'vitrine', '„vitrine“ bleibt „vitrine“');
check(tabs.resolveTab('konto') === 'konto', '„konto“ bleibt „konto“');
check(tabs.resolveTab(' VITRINE ') === 'vitrine', 'Großschreibung und Leerzeichen werden toleriert');
check(tabs.resolveTab('') === 'look', 'Leerer Wert fällt auf „look“ zurück');
check(tabs.resolveTab(null) === 'look', 'null fällt auf „look“ zurück');
check(tabs.resolveTab('shop') === 'look', 'Unbekannter Reiter fällt auf „look“ zurück');
check(tabs.resolveTab('vitrine#x') === 'look', 'Reiter mit angehängtem Sprungziel ist ungültig');
check(tabs.active() === 'look', 'Vor dem Start ist „look“ aktiv');

// ---------------------------------------------------------------- Pfeiltasten
check(tabs.stepTab('look', 1) === 'vitrine', 'Rechts von „Look“ führt zu „Vitrine“');
check(tabs.stepTab('vitrine', 1) === 'konto', 'Rechts von „Vitrine“ führt zu „Konto“');
check(tabs.stepTab('konto', 1) === 'look', 'Rechts von „Konto“ geht es im Kreis zu „Look“');
check(tabs.stepTab('konto', -1) === 'vitrine', 'Links von „Konto“ führt zu „Vitrine“');
check(tabs.stepTab('look', -1) === 'konto', 'Links von „Look“ geht es im Kreis zu „Konto“');
check(tabs.stepTab('vitrine', -1) === 'look', 'Links von „Vitrine“ führt zu „Look“');
check(tabs.stepTab('vitrine', 0) === 'vitrine', 'Richtung 0 lässt den Reiter stehen');
check(tabs.stepTab('vitrine', '1') === 'konto', 'Text-Richtung „1“ wird als Zahl gelesen');
check(tabs.stepTab('quatsch', 1) === 'vitrine', 'Ungültiger Ausgangswert startet bei „Look“');
check(tabs.stepTab('look', 'abc') === 'look', 'Ungültige Richtung lässt den Reiter stehen');

// ---------------------------------------------------------------- Sprungziele
const map = { 'trophy-vitrine': 'vitrine', 'trophy-picker-title': 'vitrine', 'showcase-game': 'look', 'inventar-sichtbarkeit': 'konto' };
check(tabs.tabFromHash('#trophy-vitrine', map) === 'vitrine', '#trophy-vitrine zeigt auf „Vitrine“');
check(tabs.tabFromHash('#showcase-game', map) === 'look', '#showcase-game zeigt auf „Look“');
check(tabs.tabFromHash('#inventar-sichtbarkeit', map) === 'konto', '#inventar-sichtbarkeit zeigt auf „Konto“');
check(tabs.tabFromHash('trophy-vitrine', map) === 'vitrine', 'Sprungziel ohne Raute wird ebenfalls erkannt');
check(tabs.tabFromHash('#unbekannt', map) === null, 'Unbekanntes Sprungziel wählt keinen Reiter');
check(tabs.tabFromHash('', map) === null, 'Leeres Sprungziel wählt keinen Reiter');
check(tabs.tabFromHash('#trophy-vitrine', null) === null, 'Ohne Zuordnung gibt es keinen Reiter');
check(tabs.tabFromHash('#', map) === null, 'Nur eine Raute wählt keinen Reiter');
check(tabs.tabFromHash('#trophy-vitrine', { 'trophy-vitrine': 'shop' }) === null, 'Ungültiger Reiter in der Zuordnung wird verworfen');
check(tabs.tabFromHash('#constructor', map) === null, 'Geerbte Eigenschaftsnamen gelten nicht als Sprungziel');

// ---------------------------------------------------------------- Editor-URLs
check(tabs.editorUrl('vitrine') === 'profile.php?edit=1&tab=vitrine', 'URL für „Vitrine“ ohne Sprungziel');
check(tabs.editorUrl('look', '', '/profile.php') === '/profile.php?edit=1&tab=look', 'Eigener Pfad wird übernommen');
check(tabs.editorUrl('konto', '#inventar-sichtbarkeit', '/profile.php') === '/profile.php?edit=1&tab=konto#inventar-sichtbarkeit', 'Sprungziel wird angehängt');
check(tabs.editorUrl('vitrine', 'trophy-vitrine', '/profile.php') === '/profile.php?edit=1&tab=vitrine#trophy-vitrine', 'Fehlende Raute wird ergänzt');
check(tabs.editorUrl('quatsch', null, '/profile.php') === '/profile.php?edit=1&tab=look', 'Unbekannter Reiter erzeugt die Look-URL');
check(tabs.editorUrl('vitrine', '#', '/profile.php') === '/profile.php?edit=1&tab=vitrine#', 'Nur die Raute bleibt erhalten');

// ---------------------------------------------------------------- Reiterliste aus dem Markup
check(eq(tabs.tabKeys(), ['look', 'vitrine', 'konto']), 'Standard-Reiterliste ist look, vitrine, konto');
check(eq(tabs.configureTabKeys('look, vitrine, konto, extra'), ['look', 'vitrine', 'konto', 'extra'])
  && tabs.resolveTab('extra') === 'extra'
  && tabs.stepTab('extra', 1) === 'look'
  && tabs.stepTab('look', -1) === 'extra',
  'Reiterliste aus data-pe-tab-keys wird für Auflösung und Pfeiltasten übernommen');
check(eq(tabs.configureTabKeys('look, look, 1x, VITRINE, konto'), ['look', 'vitrine', 'konto'])
  && tabs.resolveTab('extra') === 'look' && tabs.tabKeys().length === 3,
  'Ungültige und doppelte Schlüssel werden verworfen, danach gilt wieder Look als Standard');

console.log('\n' + (failures === 0
  ? `Alle ${checks} Reiter-Prüfungen bestanden.`
  : `${failures} von ${checks} Reiter-Prüfungen fehlgeschlagen.`));
process.exit(failures === 0 ? 0 : 1);
