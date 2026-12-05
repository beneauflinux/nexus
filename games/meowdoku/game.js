/**
 * NEXUS Arcade – Kronendoku (Meowdoku / Star Battle mit Kronen)
 * ============================================================================
 * Eine Krone pro Reihe, Spalte und Farbregion; keine zwei Kronen berühren
 * sich – auch nicht diagonal. Drei Herzen pro Rätsel.
 *
 * Angemeldete Spieler spielen serverseitig erzeugte Rätsel: Der Server kennt
 * die Lösung, prüft jeden Zug und zählt Herzen, Fehler und gelöste Rätsel.
 * Gäste erzeugen dieselbe Rätselart lokal (ohne Wertung).
 *
 * Vanilla JS · nutzt window.Platform für Session, Punkte und Spielstände.
 */
(function () {
  'use strict';

  const root = document.querySelector('.gp-meowdoku');
  if (!root) return;

  const P = window.Platform;
  if (!P) return;
  const $ = function (id) { return document.getElementById(id); };
  const GAME_KEY = root.dataset.gameKey || 'meowdoku';
  const HEARTS_MAX = 3;
  const MAX_LEVELS = 200;
  const DAILY_LEVELS = Math.max(1, parseInt(root.dataset.dailyLevels, 10) || 3);

  const DIFFS = {
    easy:   { n: 6, label: 'Leicht' },
    medium: { n: 7, label: 'Mittel' },
    hard:   { n: 8, label: 'Schwer' },
  };
  // Die Palette kommt aus dem Markup, damit PHP-Legende und Spiel dieselbe
  // Anzahl verwenden; die rg-Klassen in style.css bleiben die CSS-Seite.
  const REGION_PALETTE = Math.max(1, parseInt(root.dataset.regionPalette, 10) || 16);

  const S = {
    difficulty: 'medium',
    n: 7,
    regions: [],
    solution: null,
    crowns: [],
    marks: [],
    regionColors: [],
    edgeClasses: [],
    cells: [],
    boardKey: '',
    hearts: HEARTS_MAX,
    resets: 0,
    wrong: 0,
    level: 1,
    levelSolved: false,
    levelStars: 0,
    solved: 0,
    stars: 0,
    elapsed: 0,
    timerId: null,
    token: null,
    serverLevels: !P.isGuest,
    daily: false,
    dailyLevels: DAILY_LEVELS,
    dailyMeta: null,
    seed: 0,
    started: false,
    finished: false,
    pending: false,
    loading: false,
    loadSeq: 0,
    saveTimerId: null,
    gen: 0,
    lastFocus: null,
    lastAward: null,
    inertEls: [],
    tapTimerId: null,
    tapCell: -1,
    tapFirstWasCrown: false,
    tapLevel: 0,
    queuedTap: null,
  };

  // ------------------------------------------------------------------ Helfer

  function clamp(v, min, max) { return Math.max(min, Math.min(max, v)); }

  function randomSeed() {
    return (Math.random() * 0xFFFFFFFF) >>> 0;
  }

  /** Gleiche Ableitung wie meowdoku_level_seed() in PHP. */
  function levelSeed(seed, level) {
    return (seed + level * 0x9E3779B9) >>> 0;
  }

  function newRequestId() {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') {
      return window.crypto.randomUUID();
    }
    return Date.now().toString(36) + Math.random().toString(36).slice(2, 12);
  }

  function escapeHtml(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function announce(text) {
    const el = $('mk-status');
    if (el) el.textContent = text;
  }

  function setMessage(text) {
    const box = $('mk-message');
    if (!box) return;
    if (!text) { box.hidden = true; box.innerHTML = ''; return; }
    box.hidden = false;
    box.textContent = text;
  }

  function cellState(cell) {
    if (S.crowns.indexOf(cell) !== -1) return 'crown';
    if (S.marks.indexOf(cell) !== -1) return 'mark';
    return 'empty';
  }

  // Einmal tippen setzt/entfernt ✕ sofort. Ein zweiter Tipp auf dieselbe Zelle
  // innerhalb des Doppeltipp-Fensters setzt stattdessen die Krone; der Timer
  // dient nur der Erkennung und verzögert den Einfachzug nicht.
  const TAP_DELAY = 300;
  function clearTapWindow() {
    if (S.tapTimerId) clearTimeout(S.tapTimerId);
    S.tapTimerId = null;
    S.tapCell = -1;
    S.tapLevel = 0;
    S.tapFirstWasCrown = false;
  }

  function cancelPendingTap() {
    clearTapWindow();
    S.queuedTap = null;
  }

  function beginTapWindow(cell, firstWasCrown) {
    clearTapWindow();
    S.tapCell = cell;
    S.tapLevel = S.level;
    S.tapFirstWasCrown = firstWasCrown;
    S.tapTimerId = setTimeout(function () {
      if (S.tapLevel === S.level && S.tapCell === cell) clearTapWindow();
    }, TAP_DELAY);
  }

  function drainQueuedTap() {
    const queued = S.queuedTap;
    S.queuedTap = null;
    if (queued) handleCellTap(queued.cell, queued.double ? 2 : 1);
  }

  function handleCellTap(cell, detail) {
    if (S.finished || S.levelSolved || S.loading) return;
    const sameWindow = S.tapTimerId && S.tapCell === cell;
    const firstWasCrown = sameWindow && S.tapFirstWasCrown;
    if (S.pending) {
      // Während eines laufenden Serverzugs nicht verpuffen lassen: höchstens
      // einen Folge-Tipp vormerken und nach der Antwort ausführen. Auch ein
      // zweiter Programm-/Touch-Klick (detail 0/1) innerhalb des Fensters ist
      // ein Doppeltipp.
      if (!firstWasCrown) {
        S.queuedTap = { cell: cell, double: detail >= 2 || sameWindow };
      }
      clearTapWindow();
      return;
    }
    // Ein echter Browser-Doppelklick liefert je nach Plattform nur einen
    // click mit detail >= 2 (ohne vorherigen detail-1-Click).
    if (sameWindow && firstWasCrown) {
      // Die erste Berührung hat die Krone bereits entfernt; ein zweiter
      // Tipp soll sie nicht sofort wieder einsetzen.
      clearTapWindow();
      return;
    }
    if (detail >= 2) {
      clearTapWindow();
      performCellAction(cell, cellState(cell) === 'crown' ? 'empty' : 'crown');
      return;
    }
    if (sameWindow) {
      clearTapWindow();
      performCellAction(cell, 'crown');
      return;
    }
    clearTapWindow();
    const state = cellState(cell);
    performCellAction(cell, state === 'empty' ? 'mark' : 'empty');
    beginTapWindow(cell, state === 'crown');
  }

  // -------------------------------------------------------- Lokaler Generator

  function makeRng(seed) {
    let a = seed >>> 0;
    return function () {
      a = (a + 0x6D2B79F5) | 0;
      let t = Math.imul(a ^ (a >>> 15), 1 | a);
      t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
      return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
  }

  function shuffleWithRng(items, rng) {
    const a = items.slice();
    for (let i = a.length - 1; i > 0; i--) {
      const j = Math.min(i, Math.floor(rng() * (i + 1)));
      const tmp = a[i]; a[i] = a[j]; a[j] = tmp;
    }
    return a;
  }

  function neighborsOf(idx, n) {
    const r = Math.floor(idx / n);
    const c = idx % n;
    const out = [];
    if (r > 0) out.push(idx - n);
    if (r < n - 1) out.push(idx + n);
    if (c > 0) out.push(idx - 1);
    if (c < n - 1) out.push(idx + 1);
    return out;
  }

  /** Gültige Kronenverteilung: eine pro Zeile/Spalte, Abstand >= 2. */
  function starLayout(n, rng) {
    const cols = new Array(n).fill(-1);
    const used = new Array(n).fill(false);

    function search(row, prev) {
      if (row === n) return true;
      const order = shuffleWithRng(Array.from({ length: n }, function (_, i) { return i; }), rng);
      for (let k = 0; k < order.length; k++) {
        const c = order[k];
        if (used[c]) continue;
        if (prev >= 0 && Math.abs(c - prev) < 2) continue;
        used[c] = true;
        cols[row] = c;
        if (search(row + 1, c)) return true;
        used[c] = false;
        cols[row] = -1;
      }
      return false;
    }

    return search(0, -1) ? cols : null;
  }

  /** Lösungen zählen (maximal limit), unzugewiesene Felder sind gesperrt. */
  function countSolutions(n, regions, limit) {
    limit = limit || 2;
    let count = 0;
    let nodes = 0;
    const nodeLimit = 200000;
    let colUsed = 0;
    let regUsed = 0;

    function search(row, prevCol) {
      if (count >= limit) return;
      if (++nodes > nodeLimit) { count = limit; return; } // pathologisch: als mehrdeutig verwerfen
      if (row === n) { count++; return; }

      for (let c = 0; c < n; c++) {
        if (colUsed & (1 << c)) continue;
        if (prevCol >= 0 && Math.abs(c - prevCol) < 2) continue;

        const cell = row * n + c;
        const rg = regions[cell];
        if (rg < 0 || rg >= n) continue;
        if (regUsed & (1 << rg)) continue;

        colUsed |= (1 << c);
        regUsed |= (1 << rg);
        search(row + 1, c);
        colUsed &= ~(1 << c);
        regUsed &= ~(1 << rg);
        if (count >= limit) return;
      }
    }

    search(0, -1);
    return count;
  }

  /**
   * Regionen unter ständiger Eindeutigkeitsprüfung wachsen lassen – dieselbe
   * Idee wie im PHP-Generator. Nur Zuweisungen, die die Lösung eindeutig
   * lassen, bleiben bestehen; bei Sackgassen wird neu gestartet.
   */
  function growRegions(n, stars, rng, maxRestarts) {
    maxRestarts = maxRestarts || 40;
    const total = n * n;
    // Kompaktere Regionen: weniger große Blobs, dadurch mehr sichtbare
    // Farbwechsel und ein abwechslungsreicheres Brett.
    const cap = Math.max(3, Math.ceil(2.1 * n));

    for (let restart = 0; restart < maxRestarts; restart++) {
      const region = new Array(total).fill(-1);
      const sizes = new Array(n).fill(1);
      let assigned = 0;
      for (let row = 0; row < n; row++) {
        region[row * n + stars[row]] = row;
        assigned++;
      }

      let complete = true;
      while (assigned < total) {
        const small = [];
        const roomy = [];
        const capped = [];
        for (let cell = 0; cell < total; cell++) {
          if (region[cell] !== -1) continue;
          const seen = {};
          const ns = neighborsOf(cell, n);
          for (let k = 0; k < ns.length; k++) {
            const id = region[ns[k]];
            if (id >= 0 && !seen[id]) {
              seen[id] = true;
              const pair = [cell, id];
              if (sizes[id] === 1) small.push(pair);
              else if (sizes[id] < cap) roomy.push(pair);
              else capped.push(pair);
            }
          }
        }
        if (!small.length && !roomy.length && !capped.length) { complete = false; break; }

        let accepted = false;
        const pools = [small, roomy, capped];
        for (let p = 0; p < pools.length && !accepted; p++) {
          const pool = pools[p];
          if (!pool.length) continue;
          const order = shuffleWithRng(pool, rng);
          for (let k = 0; k < order.length; k++) {
            const cell = order[k][0];
            const id = order[k][1];
            region[cell] = id;
            if (countSolutions(n, region, 2) === 1) {
              sizes[id]++;
              assigned++;
              accepted = true;
              break;
            }
            region[cell] = -1;
          }
        }
        if (!accepted) { complete = false; break; }
      }

      if (complete && Math.max.apply(null, sizes) <= cap && Math.min.apply(null, sizes) >= 2) return region;
    }
    return null;
  }

  /** Prüft, ob alle Zellen einer Region orthogonal zusammenhängen. */
  function regionConnected(n, regions, id) {
    const cells = [];
    for (let cell = 0; cell < regions.length; cell++) {
      if (regions[cell] === id) cells.push(cell);
    }
    if (!cells.length) return false;

    const seen = {};
    seen[cells[0]] = true;
    const queue = [cells[0]];
    while (queue.length) {
      const cell = queue.pop();
      const ns = neighborsOf(cell, n);
      for (let k = 0; k < ns.length; k++) {
        const nb = ns[k];
        if (!seen[nb] && regions[nb] === id) {
          seen[nb] = true;
          queue.push(nb);
        }
      }
    }
    return Object.keys(seen).length === cells.length;
  }

  /**
   * Macht große Regionen kompakter: Randzellen wandern in benachbarte kleinere
   * Regionen, sofern die Geberregion zusammenhängend und die Lösung weiterhin
   * eindeutig bleibt. Deutlich billiger als ein noch engerer Wachstums-Cap.
   */
  function compactRegions(n, regions, solution, targetMax) {
    targetMax = Math.max(3, targetMax);
    const protectedCells = new Set(solution);
    let work = regions.slice();

    for (let pass = 0; pass < 12; pass++) {
      const sizes = {};
      for (let cell = 0; cell < work.length; cell++) {
        const id = work[cell];
        sizes[id] = (sizes[id] || 0) + 1;
      }
      const ids = Object.keys(sizes).map(Number).sort(function (a, b) {
        return (sizes[b] - sizes[a]) || (a - b);
      });

      let moved = false;
      outer: for (let ii = 0; ii < ids.length; ii++) {
        const id = ids[ii];
        if ((sizes[id] || 0) <= targetMax) continue;

        const cells = [];
        for (let cell = 0; cell < work.length; cell++) {
          if (work[cell] === id) cells.push(cell);
        }

        for (let ci = 0; ci < cells.length; ci++) {
          const cell = cells[ci];
          // Lösungskronen bleiben in ihrer Region; sonst passt die
          // gespeicherte Lösung nicht mehr zu den neuen Regionen.
          if (protectedCells.has(cell)) continue;
          const candidates = {};
          const ns = neighborsOf(cell, n);
          for (let k = 0; k < ns.length; k++) {
            const other = work[ns[k]];
            if (other !== id && (sizes[other] || 0) < targetMax) candidates[other] = true;
          }
          const others = Object.keys(candidates).map(Number).sort(function (a, b) {
            return (sizes[a] - sizes[b]) || (a - b);
          });

          for (let oi = 0; oi < others.length; oi++) {
            const other = others[oi];
            const next = work.slice();
            next[cell] = other;
            if (!regionConnected(n, next, id)) continue;
            if (countSolutions(n, next, 2) !== 1) continue;

            work = next;
            sizes[id]--;
            sizes[other]++;
            moved = true;
            break outer;
          }
        }
      }

      if (!moved) break;
    }
    return work;
  }

  function transformCell(cell, n, transform) {
    const r = Math.floor(cell / n);
    const c = cell % n;
    let nr = r;
    let nc = c;
    if (transform === 1) { nr = c; nc = n - 1 - r; }
    else if (transform === 2) { nr = n - 1 - r; nc = n - 1 - c; }
    else if (transform === 3) { nr = n - 1 - c; nc = r; }
    else if (transform === 4) { nr = r; nc = n - 1 - c; }
    else if (transform === 5) { nr = n - 1 - r; nc = c; }
    else if (transform === 6) { nr = c; nc = r; }
    else if (transform === 7) { nr = n - 1 - c; nc = n - 1 - r; }
    return nr * n + nc;
  }

  /** Eindeutige Lösung einer fertigen Regionsaufteilung suchen. */
  function findSolution(n, regions) {
    const out = [];
    let colUsed = 0;
    let regUsed = 0;

    function search(row, prevCol) {
      if (row === n) return true;
      for (let c = 0; c < n; c++) {
        if (colUsed & (1 << c)) continue;
        if (prevCol >= 0 && Math.abs(c - prevCol) < 2) continue;
        const cell = row * n + c;
        const id = regions[cell];
        if (id < 0 || id >= n || (regUsed & (1 << id))) continue;

        out.push(cell);
        colUsed |= (1 << c);
        regUsed |= (1 << id);
        if (search(row + 1, c)) return true;
        regUsed &= ~(1 << id);
        colUsed &= ~(1 << c);
        out.pop();
      }
      return false;
    }

    return search(0, -1) ? out.slice() : null;
  }

  /** Alle gültigen Kronenlayouts eines Bretts, einmalig pro Seite. */
  const ALL_LAYOUTS = {};
  function allStarLayouts(n) {
    if (ALL_LAYOUTS[n]) return ALL_LAYOUTS[n];
    const out = [];
    const cols = new Array(n).fill(-1);
    const used = new Array(n).fill(false);
    function search(row, prev) {
      if (row === n) {
        const cells = [];
        for (let r = 0; r < n; r++) cells.push(r * n + cols[r]);
        out.push(cells);
        return;
      }
      for (let c = 0; c < n; c++) {
        if (used[c] || (prev >= 0 && Math.abs(c - prev) < 2)) continue;
        used[c] = true;
        cols[row] = c;
        search(row + 1, c);
        used[c] = false;
      }
    }
    search(0, -1);
    ALL_LAYOUTS[n] = out;
    return out;
  }

  /**
   * Echter 8×8-Generator: eine eindeutige Regionenpartition wird mit
   * inkrementeller Blockierung aller konkurrierenden Kronenlayouts gesucht.
   * Backtracking korrigiert Sackgassen; die Bank bleibt nur Fallback.
   */
  function generateHardFast(seed, maxRestarts, nodeLimit) {
    maxRestarts = maxRestarts === undefined ? 120 : maxRestarts;
    nodeLimit = nodeLimit === undefined ? 4000 : nodeLimit;
    const n = 8;
    const total = 64;
    const cap = 12;
    const layouts = allStarLayouts(n);
    const byCell = Array.from({ length: total }, function () { return []; });
    const chosenKeys = new Map();
    for (let li = 0; li < layouts.length; li++) {
      const cells = layouts[li];
      for (let k = 0; k < cells.length; k++) byCell[cells[k]].push(li);
      chosenKeys.set(cells.join(','), li);
    }

    const rng = makeRng(seed);
    for (let restart = 0; restart < maxRestarts; restart++) {
      const stars = starLayout(n, rng);
      if (!stars) continue;
      const chosen = [];
      for (let row = 0; row < n; row++) chosen.push(row * n + stars[row]);
      const chosenIndex = chosenKeys.get(chosen.join(','));
      if (chosenIndex === undefined) continue;

      const region = new Array(total).fill(-1);
      const sizes = new Array(n).fill(1);
      const remaining = new Array(layouts.length).fill(n);
      const mask = new Array(layouts.length).fill(0);
      const dead = new Array(layouts.length).fill(false);
      let assigned = 0;
      for (let row = 0; row < n; row++) {
        const cell = chosen[row];
        region[cell] = row;
        assigned++;
        const affected = byCell[cell];
        for (let a = 0; a < affected.length; a++) {
          const li = affected[a];
          if (dead[li]) continue;
          if (mask[li] & (1 << row)) dead[li] = true;
          else { mask[li] |= 1 << row; remaining[li]--; }
        }
      }

      let nodes = 0;
      function search() {
        if (assigned === total) return Math.min.apply(null, sizes) >= 2;
        if (++nodes > nodeLimit) return false;

        const cells = [];
        for (let cell = 0; cell < total; cell++) {
          if (region[cell] !== -1) continue;
          const seen = {};
          const ids = [];
          const ns = neighborsOf(cell, n);
          for (let k = 0; k < ns.length; k++) {
            const id = region[ns[k]];
            if (id >= 0 && sizes[id] < cap && !seen[id]) {
              seen[id] = true;
              ids.push(id);
            }
          }
          if (ids.length) cells.push([cell, ids]);
        }
        if (!cells.length) return false;

        const ordered = shuffleWithRng(cells, rng);
        ordered.sort(function (a, b) {
          return (a[1].length - b[1].length) || (a[0] - b[0]);
        });
        const cell = ordered[0][0];
        const ids = ordered[0][1];
        for (let ii = 0; ii < ids.length; ii++) {
          const id = ids[ii];
          if (sizes[id] >= cap) continue;
          const undo = [];
          let completes = false;
          const affected = byCell[cell];
          for (let a = 0; a < affected.length; a++) {
            const li = affected[a];
            if (dead[li] || remaining[li] === 0) continue;
            undo.push([li, remaining[li], mask[li], dead[li]]);
            if (mask[li] & (1 << id)) { dead[li] = true; continue; }
            mask[li] |= 1 << id;
            remaining[li]--;
            if (remaining[li] === 0 && li !== chosenIndex) completes = true;
          }
          if (completes) {
            for (let u = undo.length - 1; u >= 0; u--) {
              remaining[undo[u][0]] = undo[u][1];
              mask[undo[u][0]] = undo[u][2];
              dead[undo[u][0]] = undo[u][3];
            }
            continue;
          }

          region[cell] = id;
          sizes[id]++;
          assigned++;
          if (search()) return true;
          assigned--;
          sizes[id]--;
          region[cell] = -1;
          for (let u = undo.length - 1; u >= 0; u--) {
            remaining[undo[u][0]] = undo[u][1];
            mask[undo[u][0]] = undo[u][2];
            dead[undo[u][0]] = undo[u][3];
          }
        }
        return false;
      }

      if (!search()) continue;
      const puzzle = diversifyHard({ n: n, regions: region, solution: chosen }, seed);
      const regionSizes = {};
      for (let i = 0; i < puzzle.regions.length; i++) {
        const id = puzzle.regions[i];
        regionSizes[id] = (regionSizes[id] || 0) + 1;
      }
      const sizeValues = Object.values(regionSizes);
      if (Math.min.apply(null, sizeValues) < 2 || Math.max.apply(null, sizeValues) > cap) continue;
      if (countSolutions(n, puzzle.regions, 2) !== 1) continue;
      return puzzle;
    }
    return null;
  }

  /** Nachbearbeitung mit eindeutigen, zusammenhängenden Zellverschiebungen. */
  function diversifyHard(puzzle, seed, moves) {
    moves = moves || 8;
    const n = 8;
    const cap = 12;
    let regions = puzzle.regions.slice();
    const protectedCells = new Set(puzzle.solution);
    const rng = makeRng((seed ^ 0xA5A5A5A5) >>> 0);

    for (let move = 0; move < moves; move++) {
      const sizes = {};
      for (let i = 0; i < regions.length; i++) sizes[regions[i]] = (sizes[regions[i]] || 0) + 1;
      const candidates = [];
      for (let cell = 0; cell < n * n; cell++) {
        if (protectedCells.has(cell)) continue;
        const id = regions[cell];
        if ((sizes[id] || 0) <= 2) continue;
        const ns = neighborsOf(cell, n);
        for (let k = 0; k < ns.length; k++) {
          const other = regions[ns[k]];
          if (other !== id && (sizes[other] || 0) < cap) candidates.push([cell, other]);
        }
      }
      if (!candidates.length) break;
      const shuffled = shuffleWithRng(candidates, rng);
      let moved = false;
      for (let ci = 0; ci < shuffled.length; ci++) {
        const cell = shuffled[ci][0];
        const other = shuffled[ci][1];
        const next = regions.slice();
        next[cell] = other;
        if (!regionConnected(n, next, regions[cell])) continue;
        if (countSolutions(n, next, 2) !== 1) continue;
        regions = next;
        moved = true;
        break;
      }
      if (!moved) break;
    }
    return { n: n, regions: regions, solution: puzzle.solution.slice() };
  }

  /**
   * Schwere 8×8-Bretter aus den vorberechneten Grundformen. Der Browser hat
   * nur die Regionen (keine Lösung); die eindeutige Lösung wird lokal
   * berechnet. PHP wählt mit demselben RNG dieselbe Grundform und Permutation.
   */
  function generateHardFromBank(seed) {
    const bank = (typeof window !== 'undefined' && Array.isArray(window.MEOWDOKU_HARD_BANK))
      ? window.MEOWDOKU_HARD_BANK : null;
    if (!bank || !bank.length) return null;
    const n = 8;
    const rng = makeRng(seed);
    const base = bank[Math.floor(rng() * bank.length)];
    if (!base || base.length !== n * n) return null;
    const transform = Math.floor(rng() * 8);
    const regions = new Array(n * n).fill(-1);
    for (let cell = 0; cell < n * n; cell++) {
      regions[transformCell(cell, n, transform)] = base[cell];
    }

    const permutation = shuffleWithRng(Array.from({ length: n }, function (_, i) { return i; }), rng);
    for (let cell = 0; cell < regions.length; cell++) regions[cell] = permutation[regions[cell]];

    const solution = findSolution(n, regions);
    if (!solution || countSolutions(n, regions, 2) !== 1) return null;
    solution.sort(function (a, b) { return a - b; });
    return { n: n, regions: regions, solution: solution };
  }

  function generatePuzzle(n, seed, maxRestarts, nodeLimit) {
    if (n === 8) {
      const fastPuzzle = generateHardFast(seed, maxRestarts, nodeLimit);
      if (fastPuzzle) return fastPuzzle;
      const bankPuzzle = generateHardFromBank(seed);
      if (bankPuzzle) return bankPuzzle;
      return null;
    }

    const rng = makeRng(seed);
    for (let layoutTry = 0; layoutTry < 20; layoutTry++) {
      const cols = starLayout(n, rng);
      if (!cols) continue;
      let regions = growRegions(n, cols, rng);
      if (!regions) continue;
      if (countSolutions(n, regions, 2) !== 1) continue;
      const solution = [];
      for (let row = 0; row < n; row++) solution.push(row * n + cols[row]);
      regions = compactRegions(n, regions, solution, Math.ceil(1.5 * n));
      if (countSolutions(n, regions, 2) !== 1) continue;
      const regionSizes = {};
      for (let i = 0; i < regions.length; i++) {
        regionSizes[regions[i]] = (regionSizes[regions[i]] || 0) + 1;
      }
      if (Math.max.apply(null, Object.values(regionSizes)) > Math.ceil(1.75 * n)) continue;
      return { n: n, regions: regions, solution: solution };
    }
    return null;
  }

  // ------------------------------------------------------------- Brettfarben

  /** Jede Region bekommt eine eigene Farbe – bei 6–8 Regionen bleiben so
   *  alle Farbflächen unterscheidbar und das Brett wirkt farbiger als eine
   *  minimale Graphenfärbung mit nur drei oder vier Farben. */
  function computeRegionColors(n, offset) {
    const colors = [];
    for (let id = 0; id < n; id++) {
      colors.push((id + offset) % REGION_PALETTE);
    }
    return colors;
  }

  function edgeClassesFor(cell, n, regions) {
    const id = regions[cell];
    const r = Math.floor(cell / n);
    const c = cell % n;
    let cls = '';
    if (r === 0 || regions[cell - n] !== id) cls += ' edge-t';
    if (c === n - 1 || regions[cell + 1] !== id) cls += ' edge-r';
    if (r === n - 1 || regions[cell + n] !== id) cls += ' edge-b';
    if (c === 0 || regions[cell - 1] !== id) cls += ' edge-l';
    return cls;
  }

  // ------------------------------------------------------------------ Rendern

  function buildBoard() {
    const board = $('mk-board');
    if (!board) return;

    S.regionColors = computeRegionColors(S.n, (S.level + S.n) % REGION_PALETTE);
    board.style.setProperty('--mk-cols', String(S.n));
    board.setAttribute('aria-rowcount', String(S.n));
    board.setAttribute('aria-colcount', String(S.n));
    board.innerHTML = '';
    S.cells = [];
    S.edgeClasses = [];

    const frag = document.createDocumentFragment();
    for (let i = 0; i < S.n * S.n; i++) {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.dataset.idx = String(i);
      btn.tabIndex = i === 0 ? 0 : -1;
      btn.setAttribute('role', 'gridcell');
      btn.setAttribute('aria-rowindex', String(Math.floor(i / S.n) + 1));
      btn.setAttribute('aria-colindex', String((i % S.n) + 1));
      btn.className = 'mk-cell rg-' + S.regionColors[S.regions[i]]
        + edgeClassesFor(i, S.n, S.regions);
      const glyph = document.createElement('span');
      glyph.className = 'mk-glyph';
      btn.appendChild(glyph);
      S.edgeClasses[i] = edgeClassesFor(i, S.n, S.regions);
      S.cells.push(btn);
      frag.appendChild(btn);
    }
    board.appendChild(frag);
    render();
  }

  function render() {
    const board = $('mk-board');
    if (!board) return;

    for (let i = 0; i < S.cells.length; i++) {
      const el = S.cells[i];
      const state = cellState(i);
      const glyph = el.querySelector('.mk-glyph');
      el.className = 'mk-cell rg-' + (S.regionColors[S.regions[i]] || 0) + S.edgeClasses[i]
        + (state === 'crown' ? ' is-crown' : '')
        + (state === 'mark' ? ' is-mark' : '');
      if (glyph) glyph.textContent = state === 'crown' ? '👑' : (state === 'mark' ? '✕' : '');
      const r = Math.floor(i / S.n) + 1;
      const c = (i % S.n) + 1;
      const region = (S.regions[i] || 0) + 1;
      el.setAttribute('aria-label',
        'Zeile ' + r + ', Spalte ' + c + ', Region ' + region + ', '
        + (state === 'crown' ? 'Krone' : state === 'mark' ? 'markiert' : 'leer'));
      el.setAttribute('aria-selected', state === 'crown' ? 'true' : 'false');
    }

    board.classList.toggle('is-solved', !!S.levelSolved);
    renderHud();
  }

  function renderHud() {
    const timeEl = $('mk-time');
    if (timeEl) timeEl.textContent = P.formatTime(S.elapsed);

    const heartsEl = $('mk-hearts');
    if (heartsEl) {
      heartsEl.innerHTML = '♥'.repeat(Math.max(0, S.hearts))
        + '<span class="is-empty">' + '♥'.repeat(Math.max(0, HEARTS_MAX - S.hearts)) + '</span>';
      heartsEl.setAttribute('aria-label', S.hearts + ' von ' + HEARTS_MAX + ' Herzen');
    }

    const levelEl = $('mk-level');
    if (levelEl) {
      levelEl.textContent = S.daily
        ? Math.min(S.solved + 1, S.dailyLevels) + '/' + S.dailyLevels
        : String(S.level);
    }
    const badge = $('mk-level-badge');
    if (badge) badge.textContent = String(S.level);

    const starsEl = $('mk-stars');
    if (starsEl) starsEl.textContent = String(S.stars);

    const progress = $('mk-progress-label');
    if (progress) progress.textContent = S.crowns.length + ' / ' + S.n + ' Kronen';

    const progressStars = $('mk-progress-stars');
    if (progressStars) {
      progressStars.textContent = '★'.repeat(S.levelStars) + '☆'.repeat(3 - S.levelStars);
      progressStars.setAttribute('aria-label', S.levelStars + ' von 3 Sternen');
    }

    const finishBtn = $('mk-finish');
    if (finishBtn) {
      finishBtn.hidden = !!S.daily;
      finishBtn.disabled = S.finished || S.solved === 0 || S.loading || S.pending;
    }
    const resetBtn = $('mk-reset');
    if (resetBtn) resetBtn.disabled = S.finished || S.levelSolved || S.loading || S.pending;

    const diffLabel = $('mk-diff-label');
    if (diffLabel) diffLabel.textContent = (DIFFS[S.difficulty] || DIFFS.medium).label;

    syncDiffButtons();
    updateDailyBanner();
  }

  function syncDiffButtons() {
    const group = $('mk-diff-group');
    if (!group) return;
    group.querySelectorAll('.diff-btn').forEach(function (btn) {
      const active = btn.dataset.diff === S.difficulty;
      btn.classList.toggle('active', active);
      btn.setAttribute('aria-pressed', active ? 'true' : 'false');
      btn.disabled = !!S.daily || !!S.loading || !!S.pending;
    });
  }

  // ---------------------------------------------------------------- Daily-Banner

  function dailyEntry(meta) {
    if (!meta || !Array.isArray(meta.games)) return null;
    for (let i = 0; i < meta.games.length; i++) {
      if (meta.games[i] && meta.games[i].game_key === GAME_KEY) return meta.games[i];
    }
    return null;
  }

  function updateDailyBanner() {
    const banner = $('mk-daily-banner');
    if (!banner) return;
    banner.hidden = !S.daily;
    if (!S.daily) return;

    const entry = dailyEntry(S.dailyMeta);
    if (entry && entry.levels) S.dailyLevels = clamp(parseInt(entry.levels, 10) || DAILY_LEVELS, 1, 20);

    const streak = $('mk-daily-streak');
    if (streak) streak.textContent = String((S.dailyMeta && S.dailyMeta.streak && S.dailyMeta.streak.current) || 0);

    const levelEl = $('mk-daily-level');
    if (levelEl) levelEl.textContent = String(Math.min(S.solved + 1, S.dailyLevels));
    const levelsEl = $('mk-daily-levels');
    if (levelsEl) levelsEl.textContent = String(S.dailyLevels);

    const countdown = $('mk-daily-countdown');
    if (countdown && S.dailyMeta && Number.isFinite(Number(S.dailyMeta.ends_in))) {
      countdown.setAttribute('data-ends-in', String(S.dailyMeta.ends_in));
      countdown.textContent = P.formatRemaining(S.dailyMeta.ends_in);
    }

    const diff = $('mk-daily-diff');
    if (diff) {
      const d = entry && entry.difficulty ? entry.difficulty : S.difficulty;
      diff.textContent = (DIFFS[d] || DIFFS.medium).label;
    }
  }

  async function loadDailyMeta() {
    if (P.isGuest) return null;
    const res = await P.get('/daily.php?game_key=' + encodeURIComponent(GAME_KEY));
    if (!res || !res.ok) return null;
    S.dailyMeta = res;
    updateDailyBanner();
    return res;
  }

  // ------------------------------------------------------------------ Timer

  function startTimer() {
    stopTimer();
    if (!S.started || S.finished) return;
    S.timerId = setInterval(function () {
      if (!S.started || S.finished) return;
      if (document.hidden) return;
      const overlay = $('mk-overlay');
      if (overlay && !overlay.hidden) return;
      S.elapsed++;
      const timeEl = $('mk-time');
      if (timeEl) timeEl.textContent = P.formatTime(S.elapsed);
      if (S.elapsed % 15 === 0) saveNow();
    }, 1000);
  }

  function stopTimer() {
    if (S.timerId) {
      clearInterval(S.timerId);
      S.timerId = null;
    }
  }

  // ------------------------------------------------------------- Spielstand

  function saveSoon() {
    if (S.saveTimerId) clearTimeout(S.saveTimerId);
    S.saveTimerId = setTimeout(saveNow, 700);
  }

  async function saveNow() {
    if (!S.started || S.finished) return;
    // Ein lokal gestarteter Fallback eines eingeloggten Spielers darf den
    // serverseitigen Spielstand nicht überschreiben. Er bleibt nur im
    // Speicher; nach einem Reload ist weiterhin der Server-Save vorhanden.
    if (!S.serverLevels && !P.isGuest) return;
    const state = {
      v: 1,
      started: true,
      finished: false,
      difficulty: S.difficulty,
      daily: S.daily,
      dailyLevels: S.dailyLevels,
      level: S.level,
      solved: S.solved,
      stars: S.stars,
      elapsed: S.elapsed,
      serverLevels: S.serverLevels,
      token: S.token,
      levelSolved: S.levelSolved,
      levelStars: S.levelStars,
    };
    if (!S.serverLevels) {
      state.seed = S.seed;
      state.local = {
        n: S.n,
        regions: S.regions.slice(),
        solution: S.solution ? S.solution.slice() : [],
        crowns: S.crowns.slice(),
        marks: S.marks.slice(),
        hearts: S.hearts,
        resets: S.resets,
        wrong: S.wrong,
        levelSolved: S.levelSolved,
        levelStars: S.levelStars,
      };
    }
    try { await P.saveGame(GAME_KEY, state); } catch (e) { /* Speichern ist optional */ }
  }

  // ------------------------------------------------------------- Server-Level

  function applyServerPuzzle(puzzle) {
    const key = puzzle.n + '|' + puzzle.regions.join(',');
    const changed = key !== S.boardKey;
    S.n = puzzle.n;
    S.regions = puzzle.regions.slice();
    S.crowns = puzzle.crowns.slice().sort(function (a, b) { return a - b; });
    S.marks = puzzle.marks.slice().sort(function (a, b) { return a - b; });
    S.hearts = puzzle.hearts;
    S.level = puzzle.level;
    S.levelSolved = !!puzzle.solved;
    S.levelStars = parseInt(puzzle.stars, 10) || 0;
    S.resets = parseInt(puzzle.resets, 10) || 0;
    S.wrong = parseInt(puzzle.wrong, 10) || 0;
    S.solution = null;
    if (changed) {
      S.boardKey = key;
      buildBoard();
    } else {
      render();
    }
  }

  async function loadServerLevel(levelNo, opts, epoch) {
    opts = opts || {};
    if (epoch === undefined) epoch = S.gen;
    if (epoch !== S.gen) return false;
    if (!S.token) {
      if (S.daily) {
        setMessage('Die Tages-Sitzung ist nicht mehr verfügbar. Bitte lade die Seite neu.');
        S.started = false;
        showDailyNotice(S.dailyMeta, false);
        return false;
      }
      return fallbackToLocal('Die Spielsitzung ist nicht mehr verfügbar.');
    }
    const res = await P.post('/meowdoku-level.php', { token: S.token, level: levelNo });
    if (epoch !== S.gen) return false;
    if (!res || !res.ok) {
      const error = (res && res.error) || 'Rätsel konnte nicht geladen werden.';
      if (S.daily) {
        setMessage(error);
        S.started = false;
        showOverlay({
          icon: '⚠️', title: 'Rätsel nicht verfügbar', sub: error, stars: '', facts: [],
          actions: [
            { label: '🏆 Tagesrangliste', cls: 'btn btn-primary', href: P.url('daily.php?game=meowdoku') },
            { label: '📚 Alle Spiele', cls: 'btn btn-ghost', href: P.url('games.php') },
          ],
        });
        return false;
      }
      return fallbackToLocal(error);
    }

    applyServerPuzzle(res.puzzle);
    S.daily = !!res.daily;
    if (res.daily_levels) S.dailyLevels = clamp(parseInt(res.daily_levels, 10) || DAILY_LEVELS, 1, 20);
    S.solved = parseInt(res.solved_levels, 10) || 0;
    S.stars = parseInt(res.stars_total, 10) || 0;
    S.elapsed = opts.syncTime ? (parseInt(res.elapsed, 10) || 0) : Math.max(S.elapsed, parseInt(res.elapsed, 10) || 0);
    S.serverLevels = true;
    setMessage('');
    render();
    startTimer();
    saveSoon();
    return true;
  }

  async function loadLocalLevel(levelNo, epoch) {
    if (epoch === undefined) epoch = S.gen;
    const n = (DIFFS[S.difficulty] || DIFFS.medium).n;
    let puzzle;
    try {
      puzzle = generatePuzzle(n, levelSeed(S.seed, levelNo));
    } catch (e) {
      puzzle = null;
    }
    if (!puzzle) {
      setMessage('Das Rätsel konnte lokal nicht erzeugt werden. Bitte starte eine neue Runde.');
      return false;
    }
    if (epoch !== S.gen) return false;

    S.n = puzzle.n;
    S.regions = puzzle.regions;
    S.solution = puzzle.solution;
    S.crowns = [];
    S.marks = [];
    S.hearts = HEARTS_MAX;
    S.resets = 0;
    S.wrong = 0;
    S.level = levelNo;
    S.levelSolved = false;
    S.levelStars = 0;
    S.boardKey = puzzle.n + '|' + puzzle.regions.join(',');
    S.serverLevels = false;
    setMessage(P.isGuest ? '' : 'Diese Runde läuft lokal – Punkte gibt es nur mit Serverprüfung.');
    buildBoard();
    startTimer();
    saveSoon();
    return true;
  }

  function fallbackToLocal(reason) {
    if (P.isGuest) {
      S.serverLevels = false;
      S.seed = randomSeed();
      return loadLocalLevel(1);
    }
    P.toast(reason + ' Du spielst lokal weiter – diese Runde wird nicht gewertet.', 'error');
    setMessage('Offline-/Serverfehler: Die Runde läuft lokal und wird nicht gewertet.');
    S.serverLevels = false;
    S.daily = false;
    S.dailyMeta = null;
    S.token = null;
    S.solved = 0;
    S.stars = 0;
    S.level = 1;
    S.levelSolved = false;
    S.levelStars = 0;
    S.elapsed = 0;
    S.seed = randomSeed();
    return loadLocalLevel(1);
  }

  async function loadLevel(levelNo, opts) {
    if (S.loading) return false;
    cancelPendingTap();
    S.lastAward = null;
    const epoch = S.gen;
    const loadId = ++S.loadSeq;
    S.loading = true;
    stopTimer();
    renderHud();
    try {
      if (levelNo > MAX_LEVELS) {
        S.loading = false;
        finishRound();
        return false;
      }
      if (S.serverLevels) return await loadServerLevel(levelNo, opts, epoch);
      return await loadLocalLevel(levelNo, epoch);
    } finally {
      if (loadId === S.loadSeq) {
        S.loading = false;
        renderHud();
      }
    }
  }

  // ------------------------------------------------------------- Züge

  function conflicts(cell) {
    const r = Math.floor(cell / S.n);
    const c = cell % S.n;
    const region = S.regions[cell];
    for (let i = 0; i < S.crowns.length; i++) {
      const other = S.crowns[i];
      if (other === cell) continue;
      const or = Math.floor(other / S.n);
      const oc = other % S.n;
      if (or === r || oc === c) return true;
      if (Math.abs(or - r) <= 1 && Math.abs(oc - c) <= 1) return true;
      if (S.regions[other] === region) return true;
    }
    return false;
  }

  function solutionMatches(crowns) {
    if (!S.solution || crowns.length !== S.n) return false;
    const a = crowns.slice().sort(function (x, y) { return x - y; });
    const b = S.solution.slice().sort(function (x, y) { return x - y; });
    for (let i = 0; i < a.length; i++) if (a[i] !== b[i]) return false;
    return true;
  }

  function removeFrom(list, cell) {
    return list.filter(function (x) { return x !== cell; });
  }

  function localMove(cell, target) {
    if (S.levelSolved) return;

    if (target === 'reset') {
      S.crowns = [];
      S.marks = [];
      S.hearts = HEARTS_MAX;
      S.resets++;
      render();
      P.toast('Rätsel zurückgesetzt – 3 Herzen, aber höchstens 1 Stern.', 'info');
      saveSoon();
      return;
    }

    if (target === 'empty') {
      S.crowns = removeFrom(S.crowns, cell);
      S.marks = removeFrom(S.marks, cell);
    } else if (target === 'mark') {
      S.crowns = removeFrom(S.crowns, cell);
      if (S.marks.indexOf(cell) === -1) S.marks.push(cell);
    } else if (target === 'crown') {
      if (S.crowns.indexOf(cell) !== -1) return;
      S.marks = removeFrom(S.marks, cell);
      if (conflicts(cell)) {
        S.hearts = Math.max(0, S.hearts - 1);
        S.wrong++;
        render();
        const exhausted = S.hearts <= 0;
        wrongFeedback(cell, S.hearts, exhausted);
        if (exhausted) {
          S.resets++;
          S.hearts = HEARTS_MAX;
          S.crowns = [];
          S.marks = [];
          render();
          P.toast('Alle Herzen verbraucht – das Rätsel beginnt neu.', 'error');
          announce('Alle Herzen verbraucht. Das Rätsel beginnt neu.');
        }
        saveSoon();
        return;
      }
      S.crowns.push(cell);
      S.crowns.sort(function (a, b) { return a - b; });
      if (S.crowns.length === S.n && solutionMatches(S.crowns)) {
        S.levelSolved = true;
        S.levelStars = S.resets > 0 ? 1 : clamp(S.hearts, 1, 3);
        S.solved++;
        S.stars += S.levelStars;
        render();
        onSolved();
        saveSoon();
        return;
      }
    }

    S.crowns.sort(function (a, b) { return a - b; });
    S.marks.sort(function (a, b) { return a - b; });
    render();
    saveSoon();
  }

  function wrongFeedback(cell, hearts, quiet) {
    const el = S.cells[cell];
    if (el) {
      el.classList.add('is-wrong');
      setTimeout(function () { el.classList.remove('is-wrong'); }, 450);
    }
    const board = $('mk-board');
    if (board) {
      board.classList.remove('is-shake');
      void board.offsetWidth;
      board.classList.add('is-shake');
      setTimeout(function () { board.classList.remove('is-shake'); }, 400);
    }
    if (navigator.vibrate) {
      try { navigator.vibrate(35); } catch (e) { /* optional */ }
    }
    if (!quiet) {
      const heartLabel = hearts === 1 ? 'Herz' : 'Herzen';
      P.toast('Autsch! Diese Krone teilt Reihe, Spalte, Region oder Nachbarschaft. Noch ' + hearts + ' ' + heartLabel + '.', 'error');
      announce('Regelwidrige Krone. Noch ' + hearts + ' ' + heartLabel + '.');
    }
  }

  async function performCellAction(cell, target) {
    if (S.finished || S.levelSolved || S.pending || S.loading) return;
    if (target === 'empty' && cellState(cell) === 'empty') return;

    if (!S.serverLevels) {
      localMove(cell, target);
      return;
    }

    const epoch = S.gen;
    S.pending = true;
    renderHud();
    const req = newRequestId();
    const res = await P.post('/meowdoku-move.php', {
      token: S.token, level: S.level, cell: cell, target: target, req: req,
    });
    if (epoch !== S.gen) return;
    S.pending = false;

    if (!res || !res.ok) {
      renderHud();
      P.toast((res && res.error) || 'Zug konnte nicht gespeichert werden.', 'error');
      drainQueuedTap();
      return;
    }

    applyServerPuzzle(res.puzzle);
    S.solved = parseInt(res.solved_levels, 10) || 0;
    S.stars = parseInt(res.stars_total, 10) || 0;
    if (res.elapsed) S.elapsed = Math.max(S.elapsed, parseInt(res.elapsed, 10) || 0);
    if (res.solved) S.lastAward = res.award || null;

    render();
    if (res.wrong) wrongFeedback(cell, S.hearts, !!res.reset);
    if (res.reset) {
      // Der Server hat das Brett neu aufgesetzt; ein während des Zuges
      // vorgemerkter Tipp darf nicht auf dem frischen Brett landen.
      S.queuedTap = null;
      P.toast('Alle Herzen verbraucht – das Rätsel beginnt neu.', 'info');
      announce('Rätsel zurückgesetzt. Drei Herzen.');
    }

    if (res.solved) {
      S.queuedTap = null;
      onSolved();
    } else {
      saveSoon();
      if (!res.reset) drainQueuedTap();
    }
  }

  async function onCell(cell, forceEmpty, detail) {
    if (forceEmpty) {
      cancelPendingTap();
      await performCellAction(cell, 'empty');
      return;
    }
    handleCellTap(cell, detail || 1);
  }

  async function resetLevel() {
    if (S.finished || S.levelSolved || S.pending || S.loading) return;
    cancelPendingTap();
    const epoch = S.gen;
    if (S.crowns.length === 0 && S.marks.length === 0 && S.hearts === HEARTS_MAX) {
      P.toast('Es gibt noch nichts zurückzusetzen.', 'info');
      return;
    }
    const ok = await P.confirm(
      'Rätsel neu starten? Alle Markierungen und Kronen werden gelöscht, die Herzen aufgefüllt. Ein Reset deckelt die Sterne dieses Rätsels auf 1.',
      { title: 'Rätsel neu starten', okLabel: 'Neu starten', cancelLabel: 'Weiter spielen' }
    );
    if (!ok) {
      const resetBtn = $('mk-reset');
      if (resetBtn) resetBtn.focus();
      return;
    }
    if (epoch !== S.gen) return;

    if (!S.serverLevels) {
      localMove(0, 'reset');
      focusBoard();
      return;
    }
    S.pending = true;
    renderHud();
    const res = await P.post('/meowdoku-move.php', {
      token: S.token, level: S.level, cell: 0, target: 'reset', req: newRequestId(),
    });
    if (epoch !== S.gen) return;
    S.pending = false;
    // Ein während des Resets vorgemerkter Tipp gehört zum alten Brett.
    S.queuedTap = null;
    if (!res || !res.ok) {
      renderHud();
      P.toast((res && res.error) || 'Rätsel konnte nicht zurückgesetzt werden.', 'error');
      return;
    }
    applyServerPuzzle(res.puzzle);
    S.solved = parseInt(res.solved_levels, 10) || 0;
    S.stars = parseInt(res.stars_total, 10) || 0;
    P.toast('Rätsel zurückgesetzt – 3 Herzen, aber höchstens 1 Stern.', 'info');
    render();
    focusBoard();
    saveSoon();
  }

  // ------------------------------------------------------------- Abschluss

  function onSolved() {
    cancelPendingTap();
    stopTimer();
    render();
    const epoch = S.gen;
    const lastDaily = S.daily && S.solved >= S.dailyLevels;
    let reward = '';
    const award = S.lastAward;
    if (award && parseInt(award.points, 10) > 0) {
      reward = '💠 <strong>+' + (parseInt(award.points, 10) || 0) + ' Punkte</strong>'
        + ' · +' + (parseInt(award.xp, 10) || 0) + ' XP';
      if (award.level_up) {
        reward += '<br>⭐ Level-Up! Level ' + (parseInt(award.level, 10) || 0) + '!';
      }
    }
    // Wie Blockfill: Das letzte Tagesrätsel wird ohne Extraklick gewertet.
    if (lastDaily) {
      setTimeout(function () {
        if (epoch === S.gen && !S.finished) finishRound();
      }, 450);
      return;
    }
    setTimeout(function () {
      if (epoch !== S.gen || S.finished) return;
      showOverlay({
        icon: '👑',
        title: 'Rätsel gelöst!',
        sub: 'Rätsel ' + S.level + ' · ' + S.levelStars + (S.levelStars === 1 ? ' Stern' : ' Sterne'),
        stars: '★'.repeat(S.levelStars) + '☆'.repeat(3 - S.levelStars),
        facts: [
          ['Zeit', P.formatTime(S.elapsed)],
          ['Herzen', String(S.hearts)],
          ['Rätsel', S.solved + (S.daily ? ' / ' + S.dailyLevels : '')],
        ],
        reward: reward,
        actions: [
          {
            label: 'Weiter ▶ Rätsel ' + (S.level + 1),
            cls: 'btn btn-primary',
            onClick: nextLevel,
          },
          { label: '🏁 Runde beenden', cls: 'btn btn-ghost', onClick: finishRound },
        ],
      });
    }, 280);
  }

  function nextLevel() {
    hideOverlay();
    if (S.daily && S.solved >= S.dailyLevels) {
      finishRound();
      return;
    }
    loadLevel(S.level + 1).then(function (ok) {
      if (ok) {
        startTimer();
        focusBoard();
      }
    });
  }

  async function finishRound() {
    if (S.finished || S.solved === 0 || S.loading || S.pending) return;
    cancelPendingTap();
    S.queuedTap = null;
    if (S.daily && S.solved < S.dailyLevels) {
      P.toast('Löse zuerst alle ' + S.dailyLevels + ' Rätsel der Tages-Challenge.', 'info');
      return;
    }

    const epoch = S.gen;
    stopTimer();
    S.finished = true;

    let awarded = null;
    if (S.serverLevels && S.token) {
      awarded = await P.submitResult(S.token, {});
      if (epoch !== S.gen) return;
      if (!awarded) {
        S.finished = false;
        startTimer();
        showOverlay({
          icon: '⚠️',
          title: 'Wertung nicht gesendet',
          sub: 'Die Verbindung zum Server war nicht verfügbar. Deine Runde ist noch offen.',
          stars: '',
          facts: [],
          actions: [
            { label: 'Erneut versuchen', cls: 'btn btn-primary', onClick: finishRound },
            { label: '📚 Alle Spiele', cls: 'btn btn-ghost', href: P.url('games.php') },
          ],
        });
        return;
      }
      S.token = null;
    }

    // Ein lokal gestarteter Fallback eines eingeloggten Spielers darf den
    // weiterhin gültigen Server-Save nicht löschen.
    if (P.isGuest || S.serverLevels) P.clearSave(GAME_KEY).catch(function () {});
    showFinishOverlay(awarded);
  }

  function showFinishOverlay(awarded) {
    const dailyTime = awarded && awarded.daily_result
      && awarded.daily_result.value_format === 'time'
      ? Number(awarded.daily_result.score_value)
      : null;
    const timeText = Number.isFinite(dailyTime) && dailyTime > 0
      ? P.formatTime(dailyTime)
      : P.formatTime(S.elapsed);

    let reward = '';
    if (awarded) {
      // run_points enthält auch die bereits pro Rätsel gutgeschriebenen
      // Beträge; points ist nur der Rest, der beim Abschluss dazukommt.
      const runPoints = awarded.run_points !== undefined
        ? (parseInt(awarded.run_points, 10) || 0)
        : (parseInt(awarded.points, 10) || 0);
      const runXp = awarded.run_xp !== undefined
        ? (parseInt(awarded.run_xp, 10) || 0)
        : (parseInt(awarded.xp, 10) || 0);
      if (runPoints > 0) {
        reward += '💠 <strong>+' + runPoints + ' Punkte</strong> · +' + runXp + ' XP';
      }
      if (awarded.personal_best) reward += '<br>🚀 Neuer persönlicher Rekord!';
      if (awarded.level_up) reward += '<br>⭐ Level-Up! Level ' + awarded.level + '!';
      (awarded.achievements || []).forEach(function (a) {
        reward += '<br>' + escapeHtml(a.icon || '🏆') + ' <strong>' + escapeHtml(a.name) + '</strong>';
      });
      if (S.daily) {
        const dr = awarded.daily_result;
        if (dr && dr.score_value > 0) {
          reward += '<br>📅 Tages-Challenge gewertet: ' + P.formatTime(Number(dr.score_value) || 0);
        }
      }
    } else if (P.isGuest) {
      reward = '🕵️ Gastmodus: Diese Runde wird nicht gespeichert und nicht gewertet.';
    } else if (!S.serverLevels) {
      reward = '⚠️ Diese Runde lief ohne Serverprüfung – keine Punkte.';
    }

    const actions = [];
    if (S.daily) {
      actions.push({ label: '🏆 Tagesrangliste', cls: 'btn btn-primary', href: P.url('daily.php?game=meowdoku') });
      actions.push({
        label: '👑 Normale Runde', cls: 'btn btn-ghost',
        onClick: function () {
          hideOverlay();
          S.finished = false;
          startRun(S.difficulty, false).then(focusBoard);
        },
      });
    } else {
      actions.push({
        label: '🔄 Neue Runde', cls: 'btn btn-primary',
        onClick: function () {
          hideOverlay();
          S.finished = false;
          startRun(S.difficulty, false).then(focusBoard);
        },
      });
    }
    actions.push({ label: '📚 Alle Spiele', cls: 'btn btn-ghost', href: P.url('games.php') });

    const starLabel = S.stars === 1 ? 'Stern' : 'Sterne';
    showOverlay({
      icon: S.daily ? '📅' : '🏁',
      title: S.daily ? 'Tages-Challenge abgeschlossen' : 'Runde beendet',
      sub: S.solved + (S.daily ? ' / ' + S.dailyLevels : '') + ' Rätsel · ' + S.stars + ' ' + starLabel,
      stars: '',
      facts: [
        ['Rätsel', S.solved + (S.daily ? ' / ' + S.dailyLevels : '')],
        ['Sterne', String(S.stars)],
        ['Zeit', timeText],
      ],
      reward: reward,
      actions: actions,
    });
  }

  // ------------------------------------------------------------------ Overlay

  function showOverlay(opts) {
    opts = opts || {};
    const overlay = $('mk-overlay');
    if (overlay.hidden) S.lastFocus = document.activeElement;
    $('mk-ov-icon').textContent = opts.icon || '👑';
    $('mk-ov-title').textContent = opts.title || '';
    $('mk-ov-sub').textContent = opts.sub || '';
    const stars = $('mk-ov-stars');
    stars.textContent = opts.stars || '';
    stars.hidden = !opts.stars;

    const facts = $('mk-ov-facts');
    facts.innerHTML = '';
    (opts.facts || []).forEach(function (pair) {
      const wrap = document.createElement('div');
      const strong = document.createElement('strong');
      strong.textContent = pair[1];
      wrap.appendChild(strong);
      wrap.appendChild(document.createTextNode(pair[0]));
      facts.appendChild(wrap);
    });

    const reward = $('mk-ov-reward');
    reward.hidden = !opts.reward;
    reward.innerHTML = opts.reward || '';

    const actions = $('mk-ov-actions');
    actions.innerHTML = '';
    (opts.actions || []).forEach(function (a) {
      let el;
      if (a.href) {
        el = document.createElement('a');
        el.href = a.href;
      } else {
        el = document.createElement('button');
        el.type = 'button';
        el.addEventListener('click', a.onClick);
      }
      el.className = a.cls || 'btn btn-primary';
      el.textContent = a.label;
      actions.appendChild(el);
    });

    overlay.hidden = false;
    setBackgroundInert(true);
    setTimeout(function () {
      if (overlay.hidden) return;
      const focusables = actions.querySelectorAll('button, a[href]');
      if (focusables.length) focusables[0].focus();
    }, 0);
  }

  function setBackgroundInert(on) {
    if (on) {
      if (S.inertEls.length) return;
      const root = $('meowdoku-root');
      const candidates = [];
      if (root) {
        for (let i = 0; i < root.children.length; i++) {
          if (root.children[i].id !== 'mk-overlay') candidates.push(root.children[i]);
        }
      }
      document.querySelectorAll('header, footer').forEach(function (el) { candidates.push(el); });
      candidates.forEach(function (el) {
        if (el && !el.inert) { el.inert = true; S.inertEls.push(el); }
      });
      return;
    }
    S.inertEls.forEach(function (el) { if (el) el.inert = false; });
    S.inertEls = [];
  }

  function hideOverlay() {
    const overlay = $('mk-overlay');
    overlay.hidden = true;
    setBackgroundInert(false);
    const target = S.lastFocus;
    S.lastFocus = null;
    if (target && document.contains(target) && !target.disabled) {
      target.focus();
    } else {
      focusBoard();
    }
    startTimer();
  }

  function focusBoard() {
    for (let i = 0; i < S.cells.length; i++) {
      if (S.cells[i] && !S.cells[i].disabled) { S.cells[i].focus(); return; }
    }
  }

  function setRovingTabindex(activeIdx) {
    for (let i = 0; i < S.cells.length; i++) {
      if (S.cells[i]) S.cells[i].tabIndex = i === activeIdx ? 0 : -1;
    }
  }

  function showDailyNotice(meta, finished) {
    const entry = dailyEntry(meta);
    let sub;
    if (finished) {
      if (entry && entry.rank) {
        sub = 'Dein Versuch ist gewertet: ' + (entry.score_label || 'Zeit') + ' '
          + (entry.value_format === 'time' ? P.formatTime(Number(entry.score_value) || 0) : (entry.score_value || 0))
          + ' · ' + (entry.points || 0) + ' Punkte · Rang #' + entry.rank + '.';
      } else {
        sub = 'Dein Versuch für heute ist bereits gewertet.';
      }
    } else {
      sub = 'Dein Versuch für heute ist bereits gestartet. Setze ihn über den Spielstand fort – ein Neustart ist nicht möglich.';
    }

    showOverlay({
      icon: '📅',
      title: 'Tages-Challenge',
      sub: sub,
      stars: '',
      facts: [],
      actions: [
        { label: '🏆 Tagesrangliste', cls: 'btn btn-primary', href: P.url('daily.php?game=meowdoku') },
        { label: '👑 Normale Runde', cls: 'btn btn-ghost', onClick: function () { hideOverlay(); startRun('medium', false).then(focusBoard); } },
      ],
    });
  }

  // ------------------------------------------------------------------ Runden

  async function startRun(difficulty, daily) {
    cancelPendingTap();
    if (S.saveTimerId) { clearTimeout(S.saveTimerId); S.saveTimerId = null; }
    stopTimer();
    // Jeder neue Lauf entwertet laufende Level-/Zuganfragen des alten Laufs.
    S.gen++;
    S.loadSeq++;
    S.loading = false;
    S.pending = false;
    const epoch = S.gen;
    // Gäste starten bewusst ohne alten lokalen Save. Bei eingeloggten Spielern
    // wird der alte Server-Save erst durch den neuen Spielstand ersetzt, wenn
    // die neue Server-Session erfolgreich geladen wurde.
    if (P.isGuest) P.clearSave(GAME_KEY).catch(function () {});

    S.difficulty = DIFFS[difficulty] ? difficulty : 'medium';
    S.daily = !!daily && !P.isGuest;
    S.dailyMeta = null;
    S.dailyLevels = DAILY_LEVELS;
    S.started = true;
    S.finished = false;
    S.lastAward = null;
    S.level = 1;
    S.solved = 0;
    S.stars = 0;
    S.levelSolved = false;
    S.levelStars = 0;
    S.elapsed = 0;
    S.token = null;
    S.serverLevels = !P.isGuest;
    S.boardKey = '';
    S.crowns = [];
    S.marks = [];
    S.hearts = HEARTS_MAX;
    S.resets = 0;
    S.wrong = 0;
    S.solution = null;
    S.seed = 0;
    setMessage('');
    updateDailyBanner();
    renderHud();

    if (S.daily) {
      const meta = await loadDailyMeta();
      if (epoch !== S.gen) return;
      const entry = dailyEntry(meta);
      if (entry && entry.finished) {
        S.started = false;
        showDailyNotice(meta, true);
        return;
      }
      if (entry && entry.difficulty) S.difficulty = entry.difficulty;
      if (entry && entry.levels) S.dailyLevels = clamp(parseInt(entry.levels, 10) || DAILY_LEVELS, 1, 20);

      const res = await P.post('/start-game.php', { game_key: GAME_KEY, daily: true });
      if (epoch !== S.gen) return;
      if (!res || !res.ok) {
        S.started = false;
        P.toast((res && res.error) || 'Tages-Challenge konnte nicht gestartet werden.', 'error');
        showDailyNotice(meta, false);
        return;
      }
      S.token = res.token;

      // Offenen Versuch fortsetzen: erstes noch nicht gelöstes Rätsel finden.
      let first = 1;
      let last = null;
      let failed = false;
      for (let l = 1; l <= S.dailyLevels; l++) {
        const r = await P.post('/meowdoku-level.php', { token: S.token, level: l });
        if (epoch !== S.gen) return;
        if (!r || !r.ok) { failed = true; break; }
        last = r;
        if (!r.puzzle.solved) { first = l; break; }
        first = l + 1;
      }
      if (failed) {
        S.started = false;
        P.toast('Der offene Tages-Versuch konnte nicht geladen werden.', 'error');
        showDailyNotice(meta, false);
        return;
      }
      if (first > S.dailyLevels) {
        if (last) {
          S.solved = parseInt(last.solved_levels, 10) || S.dailyLevels;
          S.stars = parseInt(last.stars_total, 10) || 0;
        }
        if (epoch !== S.gen) return;
        await finishRound();
        return;
      }
      if (epoch !== S.gen) return;
      await loadLevel(first, { syncTime: true });
    } else {
      const token = await P.startSession(GAME_KEY, S.difficulty);
      if (epoch !== S.gen) return;
      if (token) {
        S.token = token;
      } else {
        S.serverLevels = false;
        S.seed = randomSeed();
        setMessage('Ohne Serverprüfung: Diese Runde läuft lokal und wird nicht gewertet.');
      }
      await loadLevel(1, { syncTime: true });
    }

    if (epoch !== S.gen) return;
    updateDailyBanner();
    startTimer();
    saveSoon();
  }

  async function resumeRun(saved) {
    cancelPendingTap();
    const epoch = S.gen;
    S.difficulty = DIFFS[saved.difficulty] ? saved.difficulty : 'medium';
    S.daily = !!saved.daily && !P.isGuest;
    S.dailyLevels = clamp(parseInt(saved.dailyLevels, 10) || DAILY_LEVELS, 1, 20);
    S.started = true;
    S.finished = false;
    S.lastAward = null;
    S.serverLevels = !P.isGuest && !!saved.serverLevels;
    S.token = typeof saved.token === 'string' ? saved.token : null;
    S.solved = clamp(parseInt(saved.solved, 10) || 0, 0, MAX_LEVELS);
    S.stars = Math.max(0, parseInt(saved.stars, 10) || 0);
    S.elapsed = Math.max(0, parseInt(saved.elapsed, 10) || 0);
    S.level = clamp(parseInt(saved.level, 10) || 1, 1, MAX_LEVELS);
    S.levelSolved = !!saved.levelSolved;
    S.levelStars = clamp(parseInt(saved.levelStars, 10) || 0, 0, 3);
    S.boardKey = '';
    setMessage('');
    updateDailyBanner();

    if (S.serverLevels) {
      if (!S.token) {
        S.started = false;
        return false;
      }
      const ok = await loadServerLevel(S.level, { syncTime: true });
      if (epoch !== S.gen) return false;
      if (!ok) return false;
      if (S.levelSolved) {
        if (S.daily && S.solved >= S.dailyLevels) {
          await finishRound();
          return true;
        }
        if (S.level >= MAX_LEVELS) {
          await finishRound();
          return true;
        }
        await loadServerLevel(S.level + 1, { syncTime: true });
        if (epoch !== S.gen) return false;
      }
    } else {
      const local = saved.local;
      if (!local || !Array.isArray(local.regions) || !local.n) {
        S.started = false;
        return false;
      }
      S.n = parseInt(local.n, 10) || (DIFFS[S.difficulty] || DIFFS.medium).n;
      S.regions = local.regions.map(Number);
      S.solution = Array.isArray(local.solution) ? local.solution.map(Number) : null;
      S.crowns = (local.crowns || []).map(Number);
      S.marks = (local.marks || []).map(Number);
      S.hearts = clamp(parseInt(local.hearts, 10) || HEARTS_MAX, 0, HEARTS_MAX);
      S.resets = Math.max(0, parseInt(local.resets, 10) || 0);
      S.wrong = Math.max(0, parseInt(local.wrong, 10) || 0);
      S.seed = parseInt(saved.seed, 10) || randomSeed();
      S.levelSolved = !!local.levelSolved;
      S.levelStars = clamp(parseInt(local.levelStars, 10) || 0, 0, 3);

      if (S.levelSolved) {
        if (S.level >= MAX_LEVELS) {
          await finishRound();
          return true;
        }
        await loadLocalLevel(S.level + 1);
      } else {
        S.boardKey = S.n + '|' + S.regions.join(',');
        buildBoard();
        startTimer();
        saveSoon();
      }
      if (epoch !== S.gen) return false;
    }

    if (epoch !== S.gen) return false;
    if (S.daily) loadDailyMeta();
    updateDailyBanner();
    startTimer();
    return true;
  }

  // ------------------------------------------------------------------ Events

  function cellIndexFromEvent(e) {
    const el = e.target && e.target.closest ? e.target.closest('.mk-cell') : null;
    if (!el) return -1;
    const idx = parseInt(el.dataset.idx, 10);
    return Number.isFinite(idx) ? idx : -1;
  }

  function bindEvents() {
    const board = $('mk-board');
    if (board) {
      board.addEventListener('focusin', function (e) {
        const idx = cellIndexFromEvent(e);
        if (idx >= 0) setRovingTabindex(idx);
      });
      board.addEventListener('click', function (e) {
        const idx = cellIndexFromEvent(e);
        if (idx >= 0) onCell(idx, false, e.detail);
      });
      board.addEventListener('contextmenu', function (e) {
        const idx = cellIndexFromEvent(e);
        if (idx < 0) return;
        e.preventDefault();
        onCell(idx, true);
      });
      board.addEventListener('keydown', function (e) {
        const el = e.target.closest ? e.target.closest('.mk-cell') : null;
        if (!el) return;
        const idx = parseInt(el.dataset.idx, 10);
        if (!Number.isFinite(idx)) return;
        const r = Math.floor(idx / S.n);
        const c = idx % S.n;
        let nr = r;
        let nc = c;
        if (e.key === 'ArrowUp') nr = Math.max(0, r - 1);
        else if (e.key === 'ArrowDown') nr = Math.min(S.n - 1, r + 1);
        else if (e.key === 'ArrowLeft') nc = Math.max(0, c - 1);
        else if (e.key === 'ArrowRight') nc = Math.min(S.n - 1, c + 1);
        else if (e.key === 'Home') nc = 0;
        else if (e.key === 'End') nc = S.n - 1;
        else return;
        e.preventDefault();
        const next = S.cells[nr * S.n + nc];
        if (next) next.focus();
      });
    }

    // Fokus im Ergebnisdialog halten – die Seite dahinter bleibt tabbar.
    document.addEventListener('keydown', function (e) {
      const overlay = $('mk-overlay');
      if (!overlay || overlay.hidden || e.key !== 'Tab') return;
      const focusables = overlay.querySelectorAll('button, a[href]');
      if (!focusables.length) return;
      const first = focusables[0];
      const last = focusables[focusables.length - 1];
      const active = document.activeElement;
      if (e.shiftKey) {
        if (active === first || !overlay.contains(active)) {
          e.preventDefault();
          last.focus();
        }
      } else if (active === last || !overlay.contains(active)) {
        e.preventDefault();
        first.focus();
      }
    });

    const reset = $('mk-reset');
    if (reset) reset.addEventListener('click', resetLevel);

    const finish = $('mk-finish');
    if (finish) {
      finish.addEventListener('click', function () {
        if (S.loading || S.pending) return;
        if (S.solved === 0) {
          P.toast('Löse zuerst ein Rätsel, um die Runde zu beenden.', 'info');
          return;
        }
        finishRound();
      });
    }

    const diffGroup = $('mk-diff-group');
    if (diffGroup) {
      diffGroup.addEventListener('click', async function (e) {
        const btn = e.target.closest('.diff-btn');
        if (!btn || S.daily || btn.disabled || S.loading || S.pending) return;
        const next = btn.dataset.diff;
        if (!DIFFS[next] || next === S.difficulty) return;
        const epoch = S.gen;
        if (S.solved > 0 || S.crowns.length > 0 || S.marks.length > 0) {
          const ok = await P.confirm(
            'Schwierigkeit wechseln? Die laufende Runde startet neu. Bereits gutgeschriebene Rätsel-Belohnungen bleiben; der Rundenabschluss wird nicht gewertet.',
            { title: 'Schwierigkeit wechseln', okLabel: 'Neu starten', cancelLabel: 'Weiter spielen' }
          );
          if (!ok) { syncDiffButtons(); btn.focus(); return; }
        }
        if (epoch !== S.gen) return;
        startRun(next, false).then(focusBoard);
      });
    }

    document.addEventListener('visibilitychange', function () {
      if (document.hidden) saveNow();
    });
    window.addEventListener('beforeunload', function () { saveNow(); });
  }

  // ------------------------------------------------------------------ Init

  async function init() {
    bindEvents();
    updateDailyBanner();
    renderHud();

    let resumed = false;
    const initEpoch = S.gen;
    try {
      const saved = await P.loadGame(GAME_KEY);
      if (initEpoch !== S.gen) return;
      const valid = saved && saved.v === 1 && saved.started && !saved.finished
        && parseInt(saved.level, 10) >= 1
        && (P.isGuest
          ? !saved.serverLevels
          : saved.serverLevels && typeof saved.token === 'string' && saved.token !== '');
      if (valid) {
        const prompt = 'Dein gespeichertes Kronendoku' + (saved.daily ? ' (Tages-Challenge)' : '')
          + ' – Rätsel ' + (parseInt(saved.level, 10) || 1) + ' – wurde gefunden. Fortsetzen?';
        const go = await P.confirm(prompt, {
          title: 'Spielstand gefunden',
          okLabel: 'Fortsetzen ▶',
          cancelLabel: 'Neu beginnen',
        });
        if (initEpoch !== S.gen) return;
        if (go) {
          resumed = await resumeRun(saved);
        } else {
          P.clearSave(GAME_KEY).catch(function () {});
        }
      }
    } catch (e) { /* ohne Spielstand neu starten */ }

    if (resumed) {
      // Nach der bewussten "Fortsetzen"-Entscheidung ist der Brettfokus
      // hilfreich; beim bloßen Seitenaufruf bleibt der Fokus oben.
      if ($('mk-overlay').hidden) focusBoard();
      return;
    }

    const wantsDaily = new URLSearchParams(window.location.search).get('daily') === '1';
    if (wantsDaily && !P.isGuest) {
      const meta = await loadDailyMeta();
      const entry = dailyEntry(meta);
      if (entry && entry.finished) {
        S.daily = true;
        S.dailyMeta = meta;
        updateDailyBanner();
        showDailyNotice(meta, true);
        return;
      }
      startRun(entry && entry.difficulty ? entry.difficulty : 'medium', true);
    } else {
      if (wantsDaily && P.isGuest) {
        P.toast('Die Tages-Challenge ist nur für angemeldete Spieler.', 'info');
      }
      startRun('medium', false);
    }
  }

  if (typeof globalThis !== 'undefined' && globalThis.__MEOWDOKU_TEST__ === true) {
    globalThis.__meowdokuTest = {
      generatePuzzle: generatePuzzle,
      generateHardFast: generateHardFast,
      generateHardFromBank: generateHardFromBank,
      countSolutions: countSolutions,
      findSolution: findSolution,
      transformCell: transformCell,
      computeRegionColors: computeRegionColors,
      regionPalette: REGION_PALETTE,
      state: S,
      handleCellTap: handleCellTap,
      onCell: onCell,
      cancelPendingTap: cancelPendingTap,
      drainQueuedTap: drainQueuedTap,
    };
  } else {
    init();
  }
})();
