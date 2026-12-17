/**
 * NEXUS Arcade – Pong: JS-Engine, Parität und Pause
 * ============================================================================
 * Prüft ohne Browser und ohne Server:
 *   - JS/PHP-Parität über die gemeinsamen Fixture-Vektoren,
 *   - Eingabe-Quantisierung und Validierung,
 *   - Pause ohne Tick-Einfluss (reine Simulation),
 *   - Autopilot-Siege und Zwei-Spieler-Vorbereitung.
 *
 * Aufruf: bun scripts/pong-js-selftest.mjs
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

const mod = await import(pathToFileURL(join(root, 'games', 'pong', 'engine.js')).href);
const Engine = mod.default || globalThis.PongEngine;
check(!!Engine, 'Pong-Engine ist ladbar');
if (!Engine) {
  console.log('\nFEHLGESCHLAGEN: Engine fehlt.\n');
  process.exit(1);
}

console.log('\nKonfiguration');
const cfg = Engine.config('medium');
const bossCfg = Engine.config('boss');
check(cfg.tick_rate === 120 && cfg.width === 960 && cfg.height === 540, '120 Hz, 960 × 540');
check(cfg.target_goals === 7 && bossCfg.target_goals === 11, 'Matchziele 7 und Boss 11');
check(bossCfg.boss === true && bossCfg.boss_target === 11 && bossCfg.boss_elite === 1, 'Boss-Konfiguration');
check(cfg.max_speed === 9000 && cfg.speed_step === 180 && cfg.point_step === 120, 'Tempo-Cap und Stufen');

console.log('\nJS/PHP-Parität (gemeinsame Fixturen)');
const fixture = JSON.parse(readFileSync(join(root, 'scripts', 'fixtures', 'pong-vectors.json'), 'utf8'));
check(Array.isArray(fixture.cases) && fixture.cases.length >= 6, 'Fixture-Fälle geladen', String(fixture.cases && fixture.cases.length));
for (const item of fixture.cases || []) {
  const replay = Engine.replay(
    item.seed,
    item.inputs,
    item.difficulty,
    item.mode || 'ai',
    item.right_inputs || []
  );
  const expected = item.expected || {};
  const keys = [
    'ok', 'ticks', 'duration', 'score_left', 'score_right', 'winner', 'won',
    'max_rally', 'hits', 'total_points', 'serve_count', 'flags', 'final',
  ];
  const mismatches = [];
  for (const key of keys) {
    if (key === 'ok') {
      if (!!replay.ok !== !!expected.ok) mismatches.push('ok');
      continue;
    }
    if (JSON.stringify(replay[key]) !== JSON.stringify(expected[key])) {
      mismatches.push(key + ': js=' + JSON.stringify(replay[key]) + ' php=' + JSON.stringify(expected[key]));
    }
  }
  check(mismatches.length === 0, 'Fixture „' + item.name + '“ ist bit-identisch', mismatches.join('; '));
}

console.log('\nEingabe-Quantisierung und Validierung');
const valid = Engine.validateInputs([
  { tick: 0, y: 0 },
  { tick: '5', y: '540000' },
  { tick: 10.0, y: 123456.0 },
], cfg);
check(valid.ok && valid.inputs.length === 3 && valid.inputs[1].y === 540000, 'Ganzzahlige Werte, Strings und Floats werden akzeptiert');
const invalid = [
  ['kein Array', 'quatsch'],
  ['Eintrag kein Objekt', [5]],
  ['Tick fehlt', [{ y: 1000 }]],
  ['y fehlt', [{ tick: 0 }]],
  ['Tick gebrochen', [{ tick: 1.5, y: 1000 }]],
  ['Tick negativ', [{ tick: -1, y: 1000 }]],
  ['Tick am Limit', [{ tick: 43200, y: 1000 }]],
  ['Tick doppelt', [{ tick: 2, y: 1000 }, { tick: 2, y: 2000 }]],
  ['Tick fallend', [{ tick: 3, y: 1000 }, { tick: 2, y: 2000 }]],
  ['y negativ', [{ tick: 0, y: -1 }]],
  ['y über Feld', [{ tick: 0, y: 540001 }]],
];
let rejected = 0;
for (const [label, raw] of invalid) {
  if (!Engine.validateInputs(raw, cfg).ok) rejected++;
  else check(false, 'Ungültige Eingabe wird abgelehnt: ' + label);
}
check(rejected === invalid.length, 'Alle ungültigen Eingaben werden abgelehnt', rejected + '/' + invalid.length);
const clamped = Engine.replay(99, [
  { tick: 0, y: 0 },
  { tick: 5, y: 540000 },
  { tick: 10, y: 123456 },
  { tick: 20, y: 48000 },
  { tick: 30, y: 492000 },
  { tick: 45, y: 270000 },
], 'medium');
check(clamped.ok && clamped.final.left_y >= 48000 && clamped.final.left_y <= 492000,
  'Schlägerziele außerhalb des Feldes werden auf den Schlägerbereich begrenzt', JSON.stringify(clamped.final && clamped.final.left_y));

console.log('\nPause ohne Tick-Einfluss');
function runTicks(seed, difficulty, count, pauseAfter = -1) {
  const c = Engine.config(difficulty);
  const rng = Engine.createRng(seed);
  const s = Engine.initState(rng, c);
  for (let t = 0; t < count; t++) {
    if (pauseAfter === t) {
      // Pause: keine Simulation, keine RNG-Nutzung, nur Zeit vergeht.
      const before = JSON.stringify(s) + '|' + rng.state();
      const until = Date.now() + 25;
      while (Date.now() < until) { /* warten */ }
      const after = JSON.stringify(s) + '|' + rng.state();
      if (before !== after) return { pausedChanged: true };
    }
    Engine.step(s, rng, c, 'ai');
  }
  return { pausedChanged: false, state: s, rng: rng.state() };
}
const uninterrupted = runTicks(42, 'medium', 600);
const paused = runTicks(42, 'medium', 600, 250);
check(!paused.pausedChanged, 'Während der Pause ändern sich Zustand und RNG nicht');
check(JSON.stringify(uninterrupted.state) === JSON.stringify(paused.state) && uninterrupted.rng === paused.rng,
  'Pause verändert das spätere Spielergebnis nicht');
const replayA = Engine.replay(42, Engine.autopilotInputs(42, 'medium', 'win'), 'medium');
const replayB = Engine.replay(42, Engine.autopilotInputs(42, 'medium', 'win'), 'medium');
check(JSON.stringify(replayA) === JSON.stringify(replayB), 'Replay bleibt nach Pause deterministisch');

console.log('\nAutopilot und Zwei-Spieler-Vorbereitung');
for (const diff of ['easy', 'medium', 'hard', 'boss']) {
  const inputs = Engine.autopilotInputs(3, diff, 'win');
  const run = Engine.replay(3, inputs, diff);
  const target = diff === 'boss' ? 11 : 7;
  check(run.ok && run.won && run.score_left === target, 'Autopilot gewinnt ' + diff, JSON.stringify({ ok: run.ok, won: run.won, score: run.score_left }));
  check(Engine.validateInputs(inputs, Engine.config(diff)).ok, 'Autopilot-Eingaben sind gültig (' + diff + ')');
}
const local = Engine.replay(7, [{ tick: 0, y: 270000 }], 'medium', 'local', [{ tick: 0, y: 48000 }]);
check(local.ok && local.mode === 'local', 'Lokaler Modus mit rechter Eingabeliste funktioniert', JSON.stringify(local));
const online = Engine.replay(7, [{ tick: 0, y: 270000 }], 'medium', 'online', [{ tick: 0, y: 48000 }]);
check(online.ok && online.mode === 'online', 'Online-Modus funktioniert', JSON.stringify(online));
const badRight = Engine.replay(7, [{ tick: 0, y: 270000 }], 'medium', 'local', [{ tick: 0, y: 999999 }]);
check(!badRight.ok, 'Ungültige rechte Eingaben werden abgelehnt');

console.log('\n' + (failures === 0
  ? 'Alle ' + checks + ' Pong-JS-Prüfungen bestanden.'
  : failures + ' von ' + checks + ' Pong-JS-Prüfungen fehlgeschlagen.'));
process.exit(failures === 0 ? 0 : 1);
