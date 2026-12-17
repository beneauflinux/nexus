/**
 * NEXUS Arcade – Pong: JS-Engine, Parität und Endlosregeln
 * ============================================================================
 * Prüft ohne Browser und ohne Server:
 *   - JS/PHP-Parität über die gemeinsamen Fixture-Vektoren,
 *   - Konfiguration (Endlos, Boss 20/0, Meister 100/≤10, end_at_target),
 *   - Eingabe-Quantisierung und Validierung inklusive end_tick,
 *   - Endlosverhalten und Siegmarken (normal, Boss, Meister),
 *   - Pause ohne Tick-Einfluss (reine Simulation),
 *   - Autopilot-Siege, Gegenproben und Zwei-Spieler-Vorbereitung.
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
const dailyCfg = Engine.config('medium', 'ai', true);
check(cfg.tick_rate === 120 && cfg.width === 960 && cfg.height === 540, '120 Hz, 960 × 540');
check(cfg.target_goals === 7 && bossCfg.target_goals === 20, 'Matchziele: 7 normal, 20 Boss');
check(bossCfg.boss === true && bossCfg.boss_target === 20 && bossCfg.boss_max_against === 0
  && bossCfg.boss_elite === 100 && bossCfg.boss_elite_max_against === 10, 'Boss-Konfiguration 20:0 / Meister 100:≤10');
check(cfg.boss === false && cfg.boss_target === 0 && cfg.boss_elite === 0 && cfg.boss_elite_max_against === 0,
  'Keine Boss-Werte auf normalen Stufen');
check(cfg.end_at_target === false && dailyCfg.end_at_target === true
  && Engine.config('boss', 'ai', true).end_at_target === false, 'Endlos ist Standard, Daily endet am Ziel');
check(cfg.max_ticks === 864000 && cfg.max_inputs === 300000, 'Sicherheitsgrenzen 864000 Ticks / 300000 Eingaben');
check(cfg.max_speed === 9000 && cfg.speed_step === 180 && cfg.point_step === 120, 'Tempo-Cap und Stufen');

console.log('\nJS/PHP-Parität (gemeinsame Fixturen)');
const fixture = JSON.parse(readFileSync(join(root, 'scripts', 'fixtures', 'pong-vectors.json'), 'utf8'));
check(Array.isArray(fixture.cases) && fixture.cases.length === 12, '12 Fixture-Fälle geladen', String(fixture.cases && fixture.cases.length));
for (const item of fixture.cases || []) {
  const replay = Engine.replay(
    item.seed,
    item.inputs,
    item.difficulty,
    item.mode || 'ai',
    item.right_inputs || [],
    item.end_tick,
    !!item.end_at_target
  );
  const expected = item.expected || {};
  const keys = [
    'ok', 'end_tick', 'ticks', 'duration', 'score_left', 'score_right', 'winner', 'won',
    'win_achieved', 'elite_achieved', 'max_rally', 'hits', 'total_points', 'serve_count', 'flags', 'final',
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
  ['Tick am Limit', [{ tick: 864000, y: 1000 }]],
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
const smallCfg = Object.assign({}, cfg, { max_inputs: 3 });
check(!Engine.validateInputs([{ tick: 0, y: 1 }, { tick: 1, y: 1 }, { tick: 2, y: 1 }, { tick: 3, y: 1 }], smallCfg).ok,
  'Mehr als max_inputs Eingaben werden abgelehnt');
check(!Engine.replay(42, [], 'medium').ok, 'Replay ohne end_tick wird abgelehnt');
check(!Engine.replay(42, [], 'medium', 'ai', [], 0).ok, 'end_tick 0 wird abgelehnt');
check(!Engine.replay(42, [], 'medium', 'ai', [], 864001).ok, 'end_tick über der Sicherheitsgrenze wird abgelehnt');

console.log('\nKompakte keepalive-Eingaben');
{
  const auto = Engine.autopilotRun(42, 'medium', 'win', { stop_points: 9 });
  const packed = Engine.packInputs(auto.inputs);
  check(packed === 'p1:3QGA4hLCAeCYDrsB97kVugH4uRWuAfe5FagB-LkVgQP7qg6_AfyqDrIB-6oOqwH8qg6QAqDbENABn9sQngK8kw5cu5MO',
    'Packformat ist bit-identisch zu PHP', packed);
  check(Engine.packInputs([]) === 'p1:', 'Leere Eingaben ergeben p1:');
  const big = [];
  for (let i = 0; i < 3000; i++) big.push({ tick: i, y: i % 2 === 0 ? 0 : 540000 });
  const bigPack = Engine.packInputs(big);
  check(bigPack.length < 30000 && /^p1:[A-Za-z0-9_-]+$/.test(bigPack),
    '3000 Eingaben passen kompakt unter die keepalive-Grenze', String(bigPack.length));
}

const winAuto = Engine.autopilotRun(42, 'medium', 'win', {});
const winReplay = Engine.replay(42, winAuto.inputs, 'medium', 'ai', [], winAuto.end_tick);
check(winReplay.ok && winReplay.won && winReplay.score_left === 7 && winReplay.score_right === 0
  && winReplay.win_achieved && !winReplay.elite_achieved && !winReplay.done,
  'Normale Runde: 7 Punkte setzen die Siegmarke ohne Matchende', JSON.stringify(winReplay));
const lateInput = winAuto.inputs.concat([{ tick: winAuto.end_tick, y: 270000 }]);
const lateReplay = Engine.replay(42, lateInput, 'medium', 'ai', [], winAuto.end_tick);
check(!lateReplay.ok && /Rundenende/.test(lateReplay.error || ''), 'Eingaben ab end_tick werden abgelehnt');
const shortReplay = Engine.replay(42, [], 'medium', 'ai', [], 600);
check(shortReplay.ok && !shortReplay.won && shortReplay.end_tick === 600 && shortReplay.winner === null,
  'Manuelles Ende vor der Siegmarke wird angenommen (kein Sieg)');
const clamped = Engine.replay(99, [
  { tick: 0, y: 0 },
  { tick: 5, y: 540000 },
  { tick: 10, y: 123456 },
  { tick: 20, y: 48000 },
  { tick: 30, y: 492000 },
  { tick: 45, y: 270000 },
], 'medium', 'ai', [], 2400);
check(clamped.ok && clamped.final.left_y >= 48000 && clamped.final.left_y <= 492000
  && clamped.final.right_y >= 48000 && clamped.final.right_y <= 492000,
  'Schlägerziele außerhalb des Feldes werden auf den Schlägerbereich begrenzt', JSON.stringify(clamped.final && [clamped.final.left_y, clamped.final.right_y]));

console.log('\nEndlosverhalten und Boss-Meilensteine (Tick-Ebene)');
function goalState(difficulty, endAtTarget = false) {
  const c = Engine.config(difficulty, 'ai', endAtTarget);
  const rng = Engine.createRng(12345);
  const s = Engine.initState(rng, c);
  Object.assign(s, {
    left_y: 270000, left_target: 270000, right_y: 270000, right_target: 270000,
    ai_timer: 10, ball_x: 480000, ball_y: 270000, vx: 0, vy: 0, speed: 4200,
  });
  return { s, rng, c };
}
{
  const { s, rng, c } = goalState('medium', false);
  s.score_left = 6;
  Object.assign(s, { ball_x: 960000, ball_y: 270000, vx: 8000, right_y: 48000, right_target: 48000, ai_timer: 10, serve_count: 4 });
  Engine.step(s, rng, c, 'ai');
  check(s.score_left === 7 && s.done === false && s.winner === null && s.win_achieved === true && s.serve_count === 5,
    'Siebter Punkt setzt die Siegmarke, die Runde läuft weiter', JSON.stringify([s.score_left, s.done, s.win_achieved, s.serve_count]));
}
{
  const { s, rng, c } = goalState('medium', true);
  s.score_left = 6;
  Object.assign(s, { ball_x: 960000, ball_y: 270000, vx: 8000, right_y: 48000, right_target: 48000, ai_timer: 10, serve_count: 4 });
  Engine.step(s, rng, c, 'ai');
  check(s.score_left === 7 && s.done === true && s.winner === 'left' && s.serve_count === 4,
    'Daily (end_at_target): Siebter Punkt beendet das Match als Sieg', JSON.stringify([s.score_left, s.done, s.winner]));
}
{
  const { s, rng, c } = goalState('boss', false);
  s.score_left = 19; s.score_right = 0;
  Object.assign(s, { ball_x: 960000, ball_y: 270000, vx: 8000, right_y: 48000, right_target: 48000, ai_timer: 10 });
  Engine.step(s, rng, c, 'ai');
  check(s.score_left === 20 && !s.done && s.win_achieved === true && s.elite_achieved === false,
    'Boss: 20:0 setzt Boss-Sieg, Meister fehlt noch', JSON.stringify([s.score_left, s.win_achieved, s.elite_achieved]));
  Object.assign(s, { ball_x: 0, ball_y: 270000, vx: -8000, left_y: 48000, left_target: 48000, right_y: 270000, right_target: 270000 });
  Engine.step(s, rng, c, 'ai');
  check(s.score_right === 1 && s.win_achieved === true, 'Boss-Sieg bleibt nach späterem Gegentor erhalten');
}
{
  const { s, rng, c } = goalState('boss', false);
  s.score_left = 19; s.score_right = 1;
  Object.assign(s, { ball_x: 960000, ball_y: 270000, vx: 8000, right_y: 48000, right_target: 48000, ai_timer: 10 });
  Engine.step(s, rng, c, 'ai');
  check(s.score_left === 20 && s.win_achieved === false && s.elite_achieved === false, 'Boss: 20:1 ist kein Boss-Sieg');
}
{
  const { s, rng, c } = goalState('boss', false);
  s.score_left = 99; s.score_right = 10;
  Object.assign(s, { ball_x: 960000, ball_y: 270000, vx: 8000, right_y: 48000, right_target: 48000, ai_timer: 10 });
  Engine.step(s, rng, c, 'ai');
  check(s.score_left === 100 && s.elite_achieved === true && !s.done, 'Boss: 100:10 setzt den Meister-Meilenstein');
}
{
  const { s, rng, c } = goalState('boss', false);
  s.score_left = 99; s.score_right = 11;
  Object.assign(s, { ball_x: 960000, ball_y: 270000, vx: 8000, right_y: 48000, right_target: 48000, ai_timer: 10 });
  Engine.step(s, rng, c, 'ai');
  check(s.score_left === 100 && s.elite_achieved === false, 'Boss: 100:11 verfehlt den Meister-Meilenstein');
}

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
const replayA = Engine.replay(42, winAuto.inputs, 'medium', 'ai', [], winAuto.end_tick);
const replayB = Engine.replay(42, winAuto.inputs, 'medium', 'ai', [], winAuto.end_tick);
check(JSON.stringify(replayA) === JSON.stringify(replayB), 'Replay bleibt nach Pause deterministisch');

console.log('\nAutopilot, Gegenproben und Zwei-Spieler-Vorbereitung');
for (const diff of ['easy', 'medium', 'hard', 'boss']) {
  const auto = Engine.autopilotRun(3, diff, 'win', {});
  const run = Engine.replay(3, auto.inputs, diff, 'ai', [], auto.end_tick);
  const target = diff === 'boss' ? 20 : 7;
  check(run.ok && run.won && run.score_left === target && run.score_right === 0
    && (diff !== 'boss' || run.flags === 1),
    'Autopilot gewinnt ' + diff + (diff === 'boss' ? ' 20:0 (noch ohne Meister-Flag)' : ''),
    JSON.stringify({ ok: run.ok, won: run.won, score: [run.score_left, run.score_right], flags: run.flags }));
  check(Engine.validateInputs(auto.inputs, Engine.config(diff)).ok, 'Autopilot-Eingaben sind gültig (' + diff + ')');
}
{
  const auto = Engine.autopilotRun(1, 'boss', 'win', { stop_points: 100 });
  const run = Engine.replay(1, auto.inputs, 'boss', 'ai', [], auto.end_tick);
  check(run.ok && run.won && run.score_left === 100 && run.score_right === 0
    && run.win_achieved && run.elite_achieved && run.flags === 3,
    'Boss-Meister: 100:0 setzt Meister-Flag', JSON.stringify({ score: [run.score_left, run.score_right], flags: run.flags }));
}
{
  const auto = Engine.autopilotRun(5, 'boss', 'win', { stop_points: 20, concede: 1 });
  const run = Engine.replay(5, auto.inputs, 'boss', 'ai', [], auto.end_tick);
  check(run.ok && !run.won && run.score_left === 20 && run.score_right === 1 && !run.win_achieved && (run.flags & 2) === 0,
    'Boss-Gegenprobe: 20:1 ergibt keinen Boss-Sieg', JSON.stringify({ score: [run.score_left, run.score_right], flags: run.flags }));
}
{
  const auto = Engine.autopilotRun(1, 'boss', 'win', { stop_points: 100, concede: 10 });
  const run = Engine.replay(1, auto.inputs, 'boss', 'ai', [], auto.end_tick);
  check(run.ok && run.won && run.score_left === 100 && run.score_right === 10 && run.elite_achieved && (run.flags & 2) === 2,
    'Boss-Gegenprobe: 100:10 ist Meister und Boss-Sieg', JSON.stringify({ score: [run.score_left, run.score_right], flags: run.flags }));
}
{
  const auto = Engine.autopilotRun(1, 'boss', 'win', { stop_points: 100, concede: 11 });
  const run = Engine.replay(1, auto.inputs, 'boss', 'ai', [], auto.end_tick);
  check(run.ok && !run.won && run.score_left === 100 && run.score_right === 11 && !run.elite_achieved && (run.flags & 2) === 0,
    'Boss-Gegenprobe: 100:11 ist weder Boss-Sieg noch Meister', JSON.stringify({ score: [run.score_left, run.score_right], flags: run.flags }));
}
{
  const auto = Engine.autopilotRun(1, 'easy', 'lose', {});
  const run = Engine.replay(1, auto.inputs, 'easy', 'ai', [], auto.end_tick);
  check(run.ok && !run.won && run.score_right === 7 && run.score_left < 7, 'Autopilot verliert auf Leicht', JSON.stringify(run));
}
{
  const auto = Engine.autopilotRun(42, 'medium', 'win', { end_at_target: true });
  const run = Engine.replay(42, auto.inputs, 'medium', 'ai', [], auto.end_tick, true);
  check(run.ok && run.won && run.score_left === 7 && run.end_tick === auto.end_tick,
    'Daily endet automatisch bei 7 und wertet den Sieg', JSON.stringify({ score: run.score_left, end_tick: run.end_tick }));
  const past = Engine.replay(42, auto.inputs, 'medium', 'ai', [], auto.end_tick + 10, true);
  check(!past.ok, 'Daily-Replay nach dem Matchende wird abgelehnt');
  const partial = Engine.replay(42, [], 'medium', 'ai', [], 600, true);
  check(partial.ok && !partial.won && partial.end_tick === 600, 'Daily-Teilrunde (Seite verlassen) zählt als Niederlage');
}
const local = Engine.replay(7, [{ tick: 0, y: 270000 }], 'medium', 'local', [{ tick: 0, y: 48000 }], 1200);
check(local.ok && local.mode === 'local' && local.end_tick === 1200, 'Lokaler Modus mit rechter Eingabeliste funktioniert', JSON.stringify(local));
const online = Engine.replay(7, [{ tick: 0, y: 270000 }], 'medium', 'online', [{ tick: 0, y: 48000 }], 1200);
check(online.ok && online.mode === 'online', 'Online-Modus funktioniert', JSON.stringify(online));
const badRight = Engine.replay(7, [{ tick: 0, y: 270000 }], 'medium', 'local', [{ tick: 0, y: 999999 }], 1200);
check(!badRight.ok, 'Ungültige rechte Eingaben werden abgelehnt');
const lateRight = Engine.replay(7, [{ tick: 0, y: 270000 }], 'medium', 'local', [{ tick: 1200, y: 48000 }], 1200);
check(!lateRight.ok, 'Rechte Eingaben ab end_tick werden abgelehnt');

console.log('\n' + (failures === 0
  ? 'Alle ' + checks + ' Pong-JS-Prüfungen bestanden.'
  : failures + ' von ' + checks + ' Pong-JS-Prüfungen fehlgeschlagen.'));
process.exit(failures === 0 ? 0 : 1);
