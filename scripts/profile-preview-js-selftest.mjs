/**
 * NEXUS Arcade – Browserlogik-Test für die Profil-Vorschau im Editor
 * ============================================================================
 * Prüft ohne Browser und ohne Server die reinen Regeln des Skripts
 * assets/js/profile-preview.js:
 *   - sichtbare Erfolge stehen in Platz-Reihenfolge, Lücken und Doppel fallen weg,
 *   - die Vorschau-Hülle trägt Theme-, Banner- und Deko-Klassen wie die Profilseite,
 *   - der Avatar verbindet Farbe, Rahmen und Vorschau-Markierung,
 *   - die Vitrine trägt Rahmen- und Stil-Klassen wie im Profilkopf,
 *   - der Pin-Text folgt der Auswahl oder dem automatischen Lieblingsspiel.
 *
 * Aufruf: bun scripts/profile-preview-js-selftest.mjs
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
await import(pathToFileURL(join(root, 'assets', 'js', 'profile-preview.js')).href);
const preview = globalThis.NexusProfilePreview;
check(!!preview && typeof preview.previewSlots === 'function' && typeof preview.viewClasses === 'function'
  && typeof preview.bannerClasses === 'function'
  && typeof preview.avatarClasses === 'function' && typeof preview.trophyClasses === 'function'
  && typeof preview.pinLabel === 'function',
  'Skript stellt previewSlots, viewClasses, bannerClasses, avatarClasses, trophyClasses und pinLabel bereit');

const eq = (value, expected) => JSON.stringify(value) === JSON.stringify(expected);

// ---------------------------------------------------------------- Plätze
check(eq(preview.previewSlots([0, 0, 0]), []), 'Leere Plätze zeigen keine Erfolge');
check(eq(preview.previewSlots([11, 12, 13]), [11, 12, 13]), 'Drei belegte Plätze bleiben in ihrer Reihenfolge');
check(eq(preview.previewSlots([11, 0, 13]), [11, 13]), 'Eine Lücke auf Platz 2 rückt die Erfolge nicht nach');
check(eq(preview.previewSlots(['11', '0', '13']), [11, 13]), 'Textwerte aus dem Formular werden als Zahlen gelesen');
const slotsInput = [11, 12, 13];
const slotsCopy = preview.previewSlots(slotsInput);
check(eq(slotsCopy, [11, 12, 13]) && eq(slotsInput, [11, 12, 13]), 'Eingabeliste bleibt unverändert');
check(eq(preview.previewSlots([11, 11, 12]), [11, 12]), 'Doppelte Erfolge werden nur einmal gezeigt');
check(eq(preview.previewSlots([11, 12, 13, 14]), [11, 12, 13]), 'Höchstens drei Erfolge werden gezeigt');
check(eq(preview.previewSlots([-3, 'abc', 0]), []), 'Ungültige Werte werden ignoriert');
check(eq(preview.previewSlots(null), []), 'Fehlende Liste ergibt eine leere Vorschau');

// ---------------------------------------------------------------- Hülle
check(preview.viewClasses('', '', '') === 'profile-view pe-preview-view', 'Ohne Theme, Banner und Deko bleibt die Standard-Hülle');
check(preview.viewClasses('theme-fable', '', '') === 'profile-view pe-preview-view has-theme theme-fable', 'Theme setzt has-theme und die Theme-Klasse');
check(preview.viewClasses('', 'decor-bonsai', '') === 'profile-view pe-preview-view has-decor', 'Deko setzt has-decor');
check(preview.viewClasses('', '', 'banner-boss') === 'profile-view pe-preview-view has-banner', 'Banner setzt has-banner');
check(preview.viewClasses('theme-roses', 'decor-fable', 'banner-pong-boss') === 'profile-view pe-preview-view has-theme theme-roses has-banner has-decor', 'Theme, Banner und Deko stehen zusammen an der Hülle');
check(preview.viewClasses('theme-roses', 'decor-fable') === 'profile-view pe-preview-view has-theme theme-roses has-decor', 'Ohne Banner bleibt die Hülle wie bisher');
check(preview.bannerClasses('') === 'profile-banner pe-pv-banner pe-pv-banner-empty', 'Ohne Banner bleibt der Streifen als leere Vorschau');
check(preview.bannerClasses('banner-sudoku-boss') === 'profile-banner pe-pv-banner banner-sudoku-boss', 'Banner-Motiv kommt zum Vorschau-Streifen dazu');

// ---------------------------------------------------------------- Avatar
check(preview.avatarClasses('c14', 'frame-fable') === 'avatar c14 frame-fable pe-pv-avatar', 'Avatar verbindet Farbe, Rahmen und Vorschau-Markierung');
check(preview.avatarClasses('a3', '') === 'avatar a3 pe-pv-avatar', 'Ohne Rahmen bleibt nur die Avatarfarbe');
check(preview.avatarClasses('', '') === 'avatar a1 pe-pv-avatar', 'Ohne Farbe gilt die Standardfarbe a1');

// ---------------------------------------------------------------- Vitrine
check(preview.trophyClasses('') === 'profile-trophies pe-pv-trophies', 'Ohne Stil bleibt die Standard-Vitrine');
check(preview.trophyClasses('vitrine-gold') === 'profile-trophies pe-pv-trophies vitrine-gold', 'Stil-Klasse kommt zur Vitrine dazu');
check(preview.trophyClasses('vitrine-crystal') === 'profile-trophies pe-pv-trophies vitrine-crystal', 'Auch andere Stile setzen ihre Klasse an der Vitrine');

// ---------------------------------------------------------------- Pin
check(preview.pinLabel('0', 'Automatisch: meistgespielt', 'Schach') === 'Schach', 'Automatische Auswahl zeigt das meistgespielte Spiel');
check(preview.pinLabel('4', 'Vier gewinnt', 'Schach') === 'Vier gewinnt', 'Eigene Auswahl zeigt den Spielnamen');
check(preview.pinLabel('4', '', 'Schach') === 'Schach', 'Fehlender Optionsname fällt auf das automatische Spiel zurück');
check(preview.pinLabel('0', '', '') === 'Lieblingsspiel', 'Ohne Spielnamen steht der allgemeine Pin-Text');

console.log('');
if (failures === 0) {
  console.log(`Profil-Vorschau (JS): alle ${checks} Prüfungen bestanden.`);
  process.exit(0);
} else {
  console.log(`Profil-Vorschau (JS): ${failures} von ${checks} Prüfungen fehlgeschlagen.`);
  process.exit(1);
}
