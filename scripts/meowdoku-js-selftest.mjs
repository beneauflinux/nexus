/**
 * JS-Paritätstest für Kronendoku.
 *
 * Prüft den Browser-Generator gegen dieselben Regeln wie der PHP-Selbsttest:
 * Regionsgrenze, Zusammenhang, genau N Regionen, Eindeutigkeit, Determinismus
 * und die 16er-Farbpalette. Für schwere 8×8-Bretter werden zusätzlich der
 * echte Generator, die 200-Level-Diversität und die PHP-Fixtures geprüft.
 * Der letzte Abschnitt testet die Tipp-Queue beim Herz-Reset.
 *
 * Aufruf: bun scripts/meowdoku-js-selftest.mjs
 */
import { readFileSync } from 'node:fs';
import { createHash } from 'node:crypto';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { dirname, join } from 'node:path';

const here = dirname(fileURLToPath(import.meta.url));
const root = join(here, '..');
const fixtures = JSON.parse(readFileSync(join(here, 'fixtures', 'meowdoku-hard-8.json'), 'utf8'));

let checks = 0;
let failures = 0;
function check(ok, label, detail) {
  checks++;
  if (ok) {
    console.log('  ✓ ' + label);
    return;
  }
  failures++;
  console.log('  ✗ ' + label + (detail ? ' – ' + detail : ''));
}

function same(a, b) {
  return JSON.stringify(a) === JSON.stringify(b);
}

function neighbors(cell, n) {
  const r = Math.floor(cell / n);
  const c = cell % n;
  const out = [];
  if (r > 0) out.push(cell - n);
  if (r < n - 1) out.push(cell + n);
  if (c > 0) out.push(cell - 1);
  if (c < n - 1) out.push(cell + 1);
  return out;
}

function connected(n, regions, id) {
  const cells = [];
  for (let i = 0; i < regions.length; i++) if (regions[i] === id) cells.push(i);
  if (!cells.length) return false;
  const seen = new Set([cells[0]]);
  const queue = [cells[0]];
  while (queue.length) {
    const cell = queue.pop();
    for (const nb of neighbors(cell, n)) {
      if (!seen.has(nb) && regions[nb] === id) {
        seen.add(nb);
        queue.push(nb);
      }
    }
  }
  return seen.size === cells.length;
}

function validSolution(n, regions, solution) {
  if (!Array.isArray(solution) || solution.length !== n) return false;
  const rows = new Set();
  const cols = new Set();
  const ids = new Set();
  for (const cell of solution) {
    const r = Math.floor(cell / n);
    const c = cell % n;
    const id = regions[cell];
    if (rows.has(r) || cols.has(c) || ids.has(id)) return false;
    rows.add(r); cols.add(c); ids.add(id);
  }
  for (let i = 0; i < solution.length; i++) {
    for (let j = i + 1; j < solution.length; j++) {
      const a = solution[i];
      const b = solution[j];
      if (Math.abs(Math.floor(a / n) - Math.floor(b / n)) <= 1
          && Math.abs((a % n) - (b % n)) <= 1) return false;
    }
  }
  return true;
}

// ----- Browser-Umgebung für den IIFE-Generator stubben.
globalThis.__MEOWDOKU_TEST__ = true;
globalThis.window = {
  Platform: { isGuest: true },
  crypto: { randomUUID: () => 'test' },
};
globalThis.document = {
  querySelector: () => ({ dataset: { gameKey: 'meowdoku', regionPalette: '16', dailyLevels: '3' } }),
  getElementById: () => null,
};
globalThis.navigator = {};

await import(pathToFileURL(join(root, 'games', 'meowdoku', 'bank.js')).href);
await import(pathToFileURL(join(root, 'games', 'meowdoku', 'game.js')).href);
const api = globalThis.__meowdokuTest;
if (!api) {
  console.error('Generator-Testhaken fehlt.');
  process.exit(1);
}

console.log('\nJS-Generator: Regeln und Determinismus');
for (const [difficulty, n] of [['easy', 6], ['medium', 7], ['hard', 8]]) {
  const seeds = Array.from({ length: 12 }, (_, i) => (0x51A7 + n * 7919 + i * 104729) >>> 0);
  let balanced = true;
  let connectedAll = true;
  let regionsAll = true;
  let unique = true;
  let rules = true;
  let noSingleton = true;
  let deterministic = true;
  const started = Date.now();

  for (const seed of seeds) {
    const puzzle = api.generatePuzzle(n, seed);
    const again = api.generatePuzzle(n, seed);
    if (!puzzle || !again) { rules = false; continue; }
    if (!same(puzzle, again)) deterministic = false;
    const regions = puzzle.regions;
    const sizes = {};
    for (const id of regions) sizes[id] = (sizes[id] || 0) + 1;
    const ids = Object.keys(sizes).map(Number).sort((a, b) => a - b);
    if (Math.max(...Object.values(sizes)) > Math.ceil(1.75 * n)) balanced = false;
    if (Math.min(...Object.values(sizes)) < 2) noSingleton = false;
    if (!same(ids, Array.from({ length: n }, (_, i) => i))) regionsAll = false;
    if (!Array.from({ length: n }, (_, i) => connected(n, regions, i)).every(Boolean)) connectedAll = false;
    if (api.countSolutions(n, regions, 2) !== 1) unique = false;
    if (!validSolution(n, regions, puzzle.solution)) rules = false;
  }

  check(regionsAll, n + '×' + n + ': genau ' + n + ' Regionen');
  check(balanced, n + '×' + n + ': keine Region über 1,75×N');
  check(noSingleton, n + '×' + n + ': keine Ein-Zellen-Region');
  check(connectedAll, n + '×' + n + ': alle Regionen zusammenhängend');
  check(unique, n + '×' + n + ': Lösung eindeutig');
  check(rules, n + '×' + n + ': Lösung hält die Regeln ein');
  check(deterministic, n + '×' + n + ': gleicher Seed = gleiches Rätsel');
  console.log('    ' + seeds.length + ' Rätsel · ' + (Date.now() - started) + ' ms');
}

console.log('\nGrundlayout-Bank: alle acht Symmetrien');
{
  let bankOk = true;
  const bank = globalThis.window.MEOWDOKU_HARD_BANK || [];
  for (let b = 0; b < bank.length; b++) {
    for (let t = 0; t < 8; t++) {
      const regions = new Array(64).fill(-1);
      for (let cell = 0; cell < 64; cell++) regions[api.transformCell(cell, 8, t)] = bank[b][cell];
      const sizes = {};
      for (const id of regions) sizes[id] = (sizes[id] || 0) + 1;
      const solution = api.findSolution(8, regions);
      if (!solution || api.countSolutions(8, regions, 2) !== 1
          || Math.max(...Object.values(sizes)) > 14
          || Math.min(...Object.values(sizes)) < 2) bankOk = false;
    }
  }
  check(bankOk, bank.length + ' Grundlayouts × 8 Symmetrien sind gültig');
}

console.log('\nJS/PHP-Parität der 8×8-Bretter');
let fixtureOk = true;
for (const [seed, expected] of Object.entries(fixtures)) {
  if (!/^\d+$/.test(seed)) continue;
  const actual = api.generatePuzzle(8, Number(seed));
  const solutionHash = actual
    ? createHash('sha256').update(actual.solution.join(',')).digest('hex')
    : '';
  const ok = actual
    && actual.n === expected.n
    && same(actual.regions, expected.regions)
    && !Object.prototype.hasOwnProperty.call(expected, 'solution')
    && solutionHash === expected.solutionHash;
  if (!ok) fixtureOk = false;
  check(ok, 'Seed ' + seed);
}
check(Object.keys(fixtures).length >= 8, 'mindestens acht PHP-Fixtures');
{
  const fallback = fixtures.fallback;
  const actual = fallback ? api.generatePuzzle(8, Number(fallback.seed), 0, 0) : null;
  const solutionHash = actual
    ? createHash('sha256').update(actual.solution.join(',')).digest('hex')
    : '';
  check(!!fallback && actual
    && actual.n === fallback.n
    && same(actual.regions, fallback.regions)
    && solutionHash === fallback.solutionHash,
  'PHP/JS-Parität des erzwungenen Bank-Fallbacks');
}

console.log('\n200-Level-Diversität und Laufzeit');
function levelSeed(seed, level) {
  return (seed + level * 0x9E3779B9) >>> 0;
}
function canonicalShape(regions, n) {
  let best = null;
  for (let t = 0; t < 8; t++) {
    const mapped = new Array(n * n).fill(-1);
    for (let cell = 0; cell < n * n; cell++) {
      mapped[api.transformCell(cell, n, t)] = regions[cell];
    }
    const labels = new Map();
    let next = 0;
    const out = [];
    for (const id of mapped) {
      if (!labels.has(id)) labels.set(id, next++);
      out.push(labels.get(id));
    }
    const key = out.join(',');
    if (best === null || key < best) best = key;
  }
  return best;
}
{
  const base = 0x6D2B79F5;
  const times = [];
  const shapes = [];
  let allFast = true;
  let allValid = true;
  for (let level = 1; level <= 200; level++) {
    const started = Date.now();
    const puzzle = api.generateHardFast(levelSeed(base, level));
    times.push(Date.now() - started);
    if (!puzzle) { allFast = false; continue; }
    const sizes = {};
    for (const id of puzzle.regions) sizes[id] = (sizes[id] || 0) + 1;
    const values = Object.values(sizes);
    if (api.countSolutions(8, puzzle.regions, 2) !== 1
        || !validSolution(8, puzzle.regions, puzzle.solution)
        || Math.min(...values) < 2 || Math.max(...values) > 12) allValid = false;
    shapes.push(canonicalShape(puzzle.regions, 8));
  }
  times.sort((a, b) => a - b);
  const counts = new Map();
  for (const shape of shapes) counts.set(shape, (counts.get(shape) || 0) + 1);
  const maxRepeat = Math.max(...counts.values());
  check(allFast, '200 Level ohne leeren Generatorlauf');
  check(allValid, '200 Level sind gültig und eindeutig');
  const forcedFallback = api.generatePuzzle(8, levelSeed(base, 200), 0, 0);
  check(forcedFallback && api.countSolutions(8, forcedFallback.regions, 2) === 1
    && validSolution(8, forcedFallback.regions, forcedFallback.solution),
    'erschöpftes Fast-Budget fällt auf die Bank zurück');
  check(shapes.length >= 190, 'mindestens 190 verschiedene kanonische Formen', String(shapes.length));
  check(maxRepeat <= 2, 'keine Form mehr als zweimal in 200 Leveln', String(maxRepeat));
  check(times[Math.floor(0.95 * (times.length - 1))] < 500, 'p95 unter 500 ms', times[Math.floor(0.95 * (times.length - 1))] + ' ms');
  check(times[times.length - 1] < 2500, 'Worst Case unter 2,5 s', times[times.length - 1] + ' ms');
  console.log('    200 Level · ' + shapes.length + ' Formen · max ' + maxRepeat + '× · p95 ' + times[Math.floor(0.95 * (times.length - 1))] + ' ms · max ' + times[times.length - 1] + ' ms');
}

console.log('\nTipp-Queue und Herz-Reset');
{
  const P = window.Platform;
  const state = api.state;
  const tick = () => new Promise((resolve) => setTimeout(resolve, 0));
  const puzzle = (resets) => ({
    level: 1, n: 7, regions: new Array(49).fill(0), crowns: [], marks: [],
    hearts: 3, solved: false, stars: 0, resets: resets, wrong: 0,
  });
  let postCount = 0;
  let firstResolve = null;

  P.isGuest = false;
  P.post = function () {
    postCount++;
    if (postCount === 1) return new Promise((resolve) => { firstResolve = resolve; });
    return Promise.resolve({ ok: true, puzzle: puzzle(0) });
  };
  P.toast = function () {};
  P.formatTime = function () { return '0:00'; };
  P.saveGame = function () { return Promise.resolve(); };
  P.url = function (path) { return path; };
  P.confirm = function () { return Promise.resolve(true); };

  function resetState() {
    Object.assign(state, {
      finished: false, levelSolved: false, loading: false, pending: false,
      serverLevels: true, token: 'test', level: 1, n: 7,
      regions: new Array(49).fill(0), solution: null,
      crowns: [], marks: [], hearts: 1, resets: 0, wrong: 0,
      boardKey: 'test', cells: [], gen: 1,
    });
    api.cancelPendingTap();
  }

  // Langsamer regelwidriger letzter Kronenzug, währenddessen wird ein Tipp
  // vorgemerkt. Der Herz-Reset darf diesen Tipp nicht auf dem neuen Brett
  // ausführen.
  resetState();
  postCount = 0;
  firstResolve = null;
  api.onCell(0, false, 2);
  check(state.pending === true, 'langsamer Kronenzug ist unterwegs');
  api.onCell(1, false, 1);
  check(!!state.queuedTap && state.queuedTap.cell === 1, 'Tipp wird während des Zuges vorgemerkt');
  check(postCount === 1, 'vorgemerkter Tipp löst noch keinen zweiten Zug aus');
  firstResolve({ ok: true, wrong: true, reset: true, puzzle: puzzle(1) });
  await tick();
  await tick();
  check(state.pending === false, 'Herz-Reset beendet den laufenden Zug');
  check(state.queuedTap === null, 'Herz-Reset verwirft den vorgemerkten Tipp');
  check(postCount === 1, 'nach dem Herz-Reset wird kein alter Tipp ausgeführt');
  check(state.hearts === 3 && state.crowns.length === 0 && state.marks.length === 0,
    'Herz-Reset stellt drei Herzen und ein leeres Brett her');

  // Gegenprobe: ohne Reset wird die Queue weiterhin abgearbeitet.
  resetState();
  state.hearts = 3;
  postCount = 0;
  firstResolve = null;
  api.onCell(0, false, 2);
  api.onCell(1, false, 1);
  firstResolve({ ok: true, wrong: false, reset: false, puzzle: puzzle(0) });
  await tick();
  await tick();
  await tick();
  check(postCount === 2, 'ohne Reset wird der vorgemerkte Tipp ausgeführt');
  check(state.queuedTap === null, 'Queue ist nach dem Folgezug leer');
  check(state.pending === false, 'Folgezug ist abgeschlossen');
}

console.log('\n16er-Farbpalette');
for (const n of [6, 7, 8]) {
  const colors = api.computeRegionColors(n, 0);
  check(api.regionPalette === 16, n + '×' + n + ': Palette hat 16 Farben');
  check(new Set(colors).size === n && colors.every((c) => c >= 0 && c < 16),
    n + '×' + n + ': jede Region bekommt eine eigene Farbe');
}

console.log('');
if (failures > 0) {
  console.log('FEHLGESCHLAGEN: ' + failures + ' von ' + checks + ' Prüfungen.');
  process.exit(1);
}
console.log('Alle ' + checks + ' JS-Prüfungen bestanden.');
