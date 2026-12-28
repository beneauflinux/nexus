/**
 * NEXUS Arcade – Blockfill (Ein-Linien-Puzzle)
 * ============================================================
 * Ziel: Zeichne eine durchgängige Linie vom markierten Start durch
 * JEDES graue Feld – ohne Kreuzung – und beende sie in einer
 * unmarkierten Sackgasse.
 *
 * Jedes Level wird zur Laufzeit neu erzeugt. Die erzeugte Linie ist
 * immer eine gültige Lösung, deshalb ist jedes Rätsel garantiert lösbar.
 * Es gibt keine feste Level-Obergrenze: Level 1, 2, 3 … bis Level 125.
 *
 * Vanilla JS · nutzt window.Platform für Session, Punkte & Spielstände.
 */
(function () {
  'use strict';

  const root = document.querySelector('.gp-blockfill');
  if (!root) return;

  const GAME_KEY = root.dataset.gameKey || 'blockfill';
  const P = window.Platform;
  const $ = (id) => document.getElementById(id);
  const Result = window.GameResult;
  const MAX_ROUND_LEVELS = 200;
  const DAILY_LEVELS = 3;

  const DIFFS = {
    easy:   { n: 6, min: 16, max: 22, label: 'Leicht' },
    medium: { n: 7, min: 24, max: 30, label: 'Mittel' },
    hard:   { n: 8, min: 32, max: 40, label: 'Schwer' },
  };

  const DIRS = [[-1, 0], [1, 0], [0, -1], [0, 1]];

  // ------------------------------------------------------------------ Zustand

  const S = {
    difficulty: 'medium',
    n: 7,
    cellSet: null,
    cells: [],
    start: 0,
    solution: [],
    path: [],
    inPath: null,
    deg: null,
    endCell: -1,
    completed: false,
    badEnd: false,
    deadEnd: false,
    hintCell: -1,
    hintTimer: null,
    solved: 0,
    totalStars: 0,
    perfect: 0,
    hints: 0,
    levelHints: 0,
    hintPending: false,
    moves: 0,
    duration: 0,
    levelTime: 0,
    started: false,
    finished: false,
    token: null,
    tokenPromise: null,
    levelLog: [],
    serverLevels: false,
    daily: false,
    dailyLevels: DAILY_LEVELS,
    dailyMeta: null,
    timerId: null,
    saveTimerId: null,
    drawing: false,
    lastPointerCell: -1,
    els: [],
    gen: 0,
  };

  // Effekt-Slot: Staub, wenn die Linie vollständig ist. Die DOM-Ebene und
  // alle Teilchen liegen außerhalb von S und ändern keine Spielregel.
  const FX_IDS = ['dust', 'ember', 'gold'];

  function effectActive() {
    return window.GameEffects ? window.GameEffects.effectId(root, FX_IDS, GAME_KEY) : '';
  }

  function clearFillFx() {
    const layer = $('bf-fx');
    if (window.GameEffects) {
      if (layer) window.GameEffects.clearLayer(layer);
      window.GameEffects.markApplied(root, '');
    }
  }

  /** Staub entlang der fertigen Linie (nur bei aktivem Effekt und ohne reduzierte Bewegung). */
  function lineDust(indices) {
    if (!window.GameEffects) return 0;
    const effect = effectActive();
    if (!effect || !Array.isArray(indices) || indices.length < 1) {
      window.GameEffects.markApplied(root, '');
      return 0;
    }
    const layer = $('bf-fx');
    if (!layer) return 0;
    const layerRect = layer.getBoundingClientRect();
    const points = [];
    const stepEvery = Math.max(1, Math.ceil(indices.length / 24));
    for (let i = 0; i < indices.length && points.length < 24; i += stepEvery) {
      const cell = S.els[indices[i]];
      if (!cell || typeof cell.getBoundingClientRect !== 'function') continue;
      const r = cell.getBoundingClientRect();
      if (r.width < 1 || r.height < 1) continue;
      points.push({
        x: r.left - layerRect.left + r.width / 2,
        y: r.top - layerRect.top + r.height / 2,
      });
    }
    if (!points.length) return 0;
    const created = window.GameEffects.burst(layer, points, {
      perPoint: 1,
      max: 24,
      lifeMs: effect === 'ember' ? 380 : 450,
      kind: effect,
      gameKey: GAME_KEY,
      allowed: true,
    });
    if (created > 0) window.GameEffects.markApplied(root, effect);
    return created;
  }

  // Nur auf dem Testserver: Abschluss für den Browser-Test auslösen.
  if (root.getAttribute('data-e2e') === '1') {
    window.__blockfillE2E = {
      complete: function () {
        completePuzzle();
        return !!S.completed;
      },
    };
  }

  // ------------------------------------------------------------------ Helfer

  function rowOf(idx) { return Math.floor(idx / S.n); }
  function colOf(idx) { return idx % S.n; }

  function neighborsOf(idx, n) {
    const r = Math.floor(idx / n), c = idx % n;
    const out = [];
    if (r > 0) out.push(idx - n);
    if (r < n - 1) out.push(idx + n);
    if (c > 0) out.push(idx - 1);
    if (c < n - 1) out.push(idx + 1);
    return out;
  }

  function isAdjacent(a, b) {
    if (a < 0 || b < 0) return false;
    return Math.abs(rowOf(a) - rowOf(b)) + Math.abs(colOf(a) - colOf(b)) === 1;
  }

  function isAdjacentOn(a, b, n) {
    if (a < 0 || b < 0) return false;
    const ar = Math.floor(a / n), ac = a % n;
    const br = Math.floor(b / n), bc = b % n;
    return Math.abs(ar - br) + Math.abs(ac - bc) === 1;
  }

  function shuffle(arr) {
    const a = arr.slice();
    for (let i = a.length - 1; i > 0; i--) {
      const j = Math.floor(Math.random() * (i + 1));
      [a[i], a[j]] = [a[j], a[i]];
    }
    return a;
  }

  function shapeDegree(idx, set, n) {
    let d = 0;
    neighborsOf(idx, n).forEach((ni) => { if (set[ni]) d++; });
    return d;
  }

  // ------------------------------------------------------------------ Erzeugung

  function usedNeighborCount(idx, used, n) {
    let d = 0;
    neighborsOf(idx, n).forEach((ni) => { if (used[ni]) d++; });
    return d;
  }

  /** Ein unbenutztes Nachbarfeld, das im Shape später nur an uns grenzt. */
  function findTerminalStep(idx, used, n) {
    const options = neighborsOf(idx, n);
    for (let i = 0; i < options.length; i++) {
      const t = options[i];
      if (used[t]) continue;
      let other = 0;
      neighborsOf(t, n).forEach((ni) => {
        if (ni !== idx && used[ni]) other++;
      });
      if (other === 0) return t;
    }
    return -1;
  }

  /**
   * Selbstvermeidender Zufallsweg. Die besuchten Felder werden zum
   * Puzzle-Shape; der Weg selbst ist die Lösung. Ein Endfeld mit
   * Shape-Grad 1 ist garantiert eine Sackgasse.
   */
  function buildWalk(conf) {
    const n = conf.n;
    const total = n * n;
    const target = conf.min + Math.floor(Math.random() * (conf.max - conf.min + 1));

    for (let restart = 0; restart < 8; restart++) {
      const used = new Uint8Array(total);
      let cell = Math.floor(Math.random() * total);
      const path = [cell];
      used[cell] = 1;

      for (let step = 0; step < total * 5; step++) {
        // Natürliches Ende: aktuelles Feld hat nur den Vorgänger als Nachbar.
        if (path.length >= target && usedNeighborCount(cell, used, n) === 1) {
          return path.slice();
        }

        // Gezielter Endschritt in eine neue Sackgasse.
        if (path.length >= conf.min) {
          const term = findTerminalStep(cell, used, n);
          if (term !== -1 && path.length >= target - 1) {
            path.push(term);
            return path;
          }
        }

        if (path.length >= conf.max + 8) break;

        const options = neighborsOf(cell, n).filter((ni) => !used[ni]);
        if (!options.length) break;

        // Gewichtet: snaky Wege bevorzugen, enge 2×2-Knoten meiden.
        let totalWeight = 0;
        const weighted = options.map((ni) => {
          const around = usedNeighborCount(ni, used, n);
          let w = 1.2;
          if (around === 1) w = 1.4;
          else if (around === 2) w = 0.7;
          else if (around >= 3) w = 0.15;
          totalWeight += w;
          return { ni: ni, w: w };
        });

        let pick = Math.random() * totalWeight;
        let next = weighted[0].ni;
        for (let i = 0; i < weighted.length; i++) {
          pick -= weighted[i].w;
          if (pick <= 0) { next = weighted[i].ni; break; }
        }

        cell = next;
        used[cell] = 1;
        path.push(cell);
      }
    }
    return null;
  }

  /** Notfall: eine einfache gerade Linie ist immer eine gültige Lösung. */
  function lineFallback(conf) {
    const n = conf.n;
    const len = Math.min(conf.min, n);
    const row = Math.floor(Math.random() * n);
    const maxStart = n - len;
    const c0 = maxStart > 0 ? Math.floor(Math.random() * (maxStart + 1)) : 0;
    const path = [];
    for (let i = 0; i < len; i++) path.push(row * n + c0 + i);
    return path;
  }

  function analyzePath(path, n) {
    const set = new Uint8Array(n * n);
    path.forEach((idx) => { set[idx] = 1; });

    let deadEnds = 0, branches = 0;
    path.forEach((idx) => {
      const d = shapeDegree(idx, set, n);
      if (d === 1) deadEnds++;
      if (d >= 3) branches++;
    });
    return { set: set, deadEnds: deadEnds, branches: branches };
  }

  function generatePuzzle(difficulty) {
    const conf = DIFFS[difficulty] || DIFFS.medium;
    let best = null, bestScore = -1;

    for (let attempt = 0; attempt < 60; attempt++) {
      const path = buildWalk(conf);
      if (!path) continue;
      if (path.length < conf.min - 2) continue;

      const info = analyzePath(path, conf.n);
      const end = path[path.length - 1];
      const start = path[0];
      const endDeg = shapeDegree(end, info.set, conf.n);
      if (endDeg !== 1) {
        // Falls das Ende keine Sackgasse ist, den Weg andersherum prüfen.
        if (shapeDegree(start, info.set, conf.n) !== 1) continue;
        path.reverse();
      }

      const score = path.length + info.deadEnds * 4 + info.branches * 2;
      if (score > bestScore) {
        best = path.slice();
        bestScore = score;
      }
      if (path.length >= conf.min && info.deadEnds >= 3 && path.length <= conf.max) break;
    }

    let finalPath = (best || lineFallback(conf)).slice();
    let info = analyzePath(finalPath, conf.n);
    if (shapeDegree(finalPath[finalPath.length - 1], info.set, conf.n) !== 1) {
      const reversed = finalPath.slice().reverse();
      const infoRev = analyzePath(reversed, conf.n);
      if (shapeDegree(reversed[reversed.length - 1], infoRev.set, conf.n) === 1) {
        finalPath = reversed;
        info = infoRev;
      } else {
        finalPath = lineFallback(conf);
        info = analyzePath(finalPath, conf.n);
      }
    }

    return {
      n: conf.n,
      path: finalPath,
      cells: finalPath.slice(),
      start: finalPath[0],
      set: info.set,
    };
  }

  // ------------------------------------------------------------------ Board

  function paintBoard() {
    if (!S.cellSet) return;
    const last = S.path.length ? S.path[S.path.length - 1] : -1;

    for (let i = 0; i < S.n * S.n; i++) {
      const el = S.els[i];
      if (!el) continue;
      let cls = 'bf-cell';

      if (!S.cellSet[i]) {
        cls += ' is-gap';
      } else {
        cls += ' is-playable';
        if (S.inPath[i]) cls += ' is-path';
        if (i === S.start) cls += ' is-start';
        if (S.completed && i === S.endCell) cls += ' is-finish';
        else if (i === last) {
          if (S.badEnd) cls += ' is-bad';
          else if (S.deadEnd) cls += ' is-dead';
          else cls += ' is-current';
        }
        if (i === S.hintCell) cls += ' is-hint';
      }
      el.className = cls;
    }
    renderLine();
  }

  function buildBoard() {
    const board = $('bf-board');
    board.style.setProperty('--bf-cols', String(S.n));
    board.innerHTML = '';
    S.els = [];
    const frag = document.createDocumentFragment();
    for (let i = 0; i < S.n * S.n; i++) {
      const el = document.createElement('div');
      el.className = 'bf-cell';
      el.dataset.idx = String(i);
      S.els.push(el);
      frag.appendChild(el);
    }
    board.appendChild(frag);

    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.classList.add('bf-line');
    svg.setAttribute('aria-hidden', 'true');
    ['bf-line-glow', 'bf-line-core', 'bf-line-flow'].forEach((name) => {
      const p = document.createElementNS('http://www.w3.org/2000/svg', 'path');
      p.setAttribute('class', name);
      svg.appendChild(p);
    });
    board.appendChild(svg);
  }

  /**
   * Verbindet die Mittelpunkte aller Linienfelder. Dadurch ist nicht nur
   * sichtbar, welche Felder belegt sind, sondern auch der tatsächliche Verlauf.
   */
  function renderLine() {
    const board = $('bf-board');
    const svg = board.querySelector('.bf-line');
    if (!svg) return;

    if (S.path.length < 2) {
      svg.style.display = 'none';
      return;
    }

    const boardRect = board.getBoundingClientRect();
    const w = board.clientWidth;
    const h = board.clientHeight;
    if (w < 1 || h < 1) return;

    const points = S.path.map((idx) => {
      const el = S.els[idx];
      if (!el) return null;
      const r = el.getBoundingClientRect();
      return [
        r.left - boardRect.left - board.clientLeft + r.width / 2,
        r.top - boardRect.top - board.clientTop + r.height / 2,
      ];
    }).filter(Boolean);
    if (points.length < 2) {
      svg.style.display = 'none';
      return;
    }

    const d = points.map((p, i) => (i === 0 ? 'M' : 'L') + p[0].toFixed(1) + ' ' + p[1].toFixed(1)).join(' ');
    svg.setAttribute('viewBox', '0 0 ' + w + ' ' + h);
    svg.querySelectorAll('path').forEach((p) => p.setAttribute('d', d));
    svg.style.display = '';
  }

  function updateProgress() {
    const total = S.cells.length || 1;
    const painted = S.path.length;
    const pct = Math.round((painted / total) * 100);
    $('bf-progress-fill').style.width = pct + '%';
    $('bf-progress-label').textContent = painted + ' / ' + total + ' Felder';
    $('bf-progress').setAttribute('aria-valuenow', String(pct));
  }

  function syncDiffButtons() {
    const group = $('bf-diff-group');
    if (!group) return;
    group.querySelectorAll('.diff-btn').forEach((btn) => {
      const active = btn.dataset.diff === S.difficulty;
      btn.classList.toggle('active', active);
      btn.setAttribute('aria-pressed', active ? 'true' : 'false');
      btn.disabled = !!S.daily;
    });
  }

  function updateHud() {
    const level = S.completed ? S.solved : S.solved + 1;
    $('bf-level').textContent = S.daily
      ? Math.min(level, S.dailyLevels) + ' / ' + S.dailyLevels
      : String(level);
    $('bf-stars').textContent = String(S.totalStars);
    $('bf-time').textContent = P.formatTime(S.duration);
    $('bf-undo').disabled = S.finished || S.completed || S.path.length <= 1;
    $('bf-finish').hidden = !!S.daily;
    $('bf-finish').disabled = S.finished || S.solved === 0;
    $('bf-hint').disabled = S.finished || S.completed || S.hintPending;
    $('bf-reset').disabled = S.finished || S.completed;
    syncDiffButtons();
    $('bf-diff-label').textContent = (DIFFS[S.difficulty] || DIFFS.medium).label;
  }

  function updateMessage() {
    const box = $('bf-message');
    if (S.finished || S.completed) {
      box.hidden = true;
      return;
    }
    if (S.badEnd) {
      box.hidden = false;
      box.innerHTML = '<strong>Das Ende liegt an einer Kreuzung.</strong> Die Linie muss in einer Sackgasse enden – nimm Züge zurück.';
      return;
    }
    if (S.deadEnd) {
      box.hidden = false;
      box.innerHTML = '<strong>Sackgasse!</strong> Von hier erreichst du nicht mehr alle Felder – nimm Züge zurück.';
      return;
    }
    box.hidden = true;
  }

  function refresh() {
    paintBoard();
    updateProgress();
    updateHud();
    updateMessage();
  }

  // ------------------------------------------------------------------ Spielzug

  function setPath(path) {
    S.path = path.slice();
    S.inPath = new Uint8Array(S.n * S.n);
    S.path.forEach((idx) => { S.inPath[idx] = 1; });
    S.badEnd = false;
    S.deadEnd = false;
    S.endCell = -1;
    clearHint();
  }

  function clearHint() {
    if (S.hintTimer) { clearTimeout(S.hintTimer); S.hintTimer = null; }
    S.hintCell = -1;
  }

  function hasUnvisitedNeighbor(idx) {
    const ns = neighborsOf(idx, S.n);
    for (let i = 0; i < ns.length; i++) {
      if (S.cellSet[ns[i]] && !S.inPath[ns[i]]) return true;
    }
    return false;
  }

  function extendTo(idx) {
    if (S.finished || S.completed) return false;
    if (!S.cellSet[idx]) return false;

    const pos = S.path.indexOf(idx);
    if (pos >= 0) {
      if (pos < S.path.length - 1) {
        setPath(S.path.slice(0, pos + 1));
        refresh();
        saveSoon();
      }
      return true;
    }

    const end = S.path[S.path.length - 1];
    if (!isAdjacent(end, idx)) {
      const board = $('bf-board');
      board.classList.remove('is-shake');
      void board.offsetWidth;
      board.classList.add('is-shake');
      return false;
    }

    clearHint();
    S.path.push(idx);
    S.inPath[idx] = 1;
    S.moves++;
    S.badEnd = false;
    S.deadEnd = false;

    if (S.path.length >= S.cells.length) {
      if (shapeDegree(idx, S.cellSet, S.n) === 1) {
        S.endCell = idx;
        completePuzzle();
      } else {
        S.badEnd = true;
        S.endCell = idx;
        refresh();
        saveSoon();
      }
      return true;
    }

    if (!hasUnvisitedNeighbor(idx)) S.deadEnd = true;

    refresh();
    saveSoon();
    return true;
  }

  function undo() {
    if (S.finished || S.completed || S.path.length <= 1) return;
    clearHint();
    setPath(S.path.slice(0, -1));
    refresh();
    saveSoon();
  }

  function resetLevel() {
    if (S.finished || S.completed) return;
    setPath([S.start]);
    refresh();
    saveSoon();
    P.toast('Level zurückgesetzt – die Linie beginnt wieder am Start.', 'info');
  }

  // ------------------------------------------------------------------ Hinweis

  /** Sucht ab der aktuellen Linie einen gültigen nächsten Schritt. */
  function findHint() {
    const total = S.cells.length;
    if (S.path.length >= total || !S.solution) return -1;

    // Schnellster Fall: die aktuelle Linie ist ein Präfix der Lösung.
    let prefix = true;
    for (let i = 0; i < S.path.length; i++) {
      if (S.path[i] !== S.solution[i]) { prefix = false; break; }
    }
    if (prefix) return S.solution[S.path.length];

    const n = S.n;
    const visited = new Uint8Array(n * n);
    S.path.forEach((idx) => { visited[idx] = 1; });
    const end = S.path[S.path.length - 1];
    let budget = 120000;

    function unvisitedNeighborCount(idx) {
      let c = 0;
      neighborsOf(idx, n).forEach((ni) => { if (S.cellSet[ni] && !visited[ni]) c++; });
      return c;
    }

    function dfs(cur, depth) {
      if (depth === total) return S.deg[cur] === 1 ? [] : null;
      if (--budget < 0) return undefined;

      const opts = neighborsOf(cur, n)
        .filter((ni) => S.cellSet[ni] && !visited[ni]);
      if (!opts.length) return null;

      // Sackgassen-Prüfung: unbesuchte Felder ohne erreichbaren Nachbarn.
      for (let i = 0; i < total; i++) {
        const cell = S.cells[i];
        if (visited[cell]) continue;
        if (unvisitedNeighborCount(cell) === 0 && !isAdjacent(cur, cell)) return null;
      }

      opts.sort((a, b) => unvisitedNeighborCount(a) - unvisitedNeighborCount(b));

      for (let i = 0; i < opts.length; i++) {
        const next = opts[i];
        visited[next] = 1;
        const rest = dfs(next, depth + 1);
        if (rest) return [next].concat(rest);
        visited[next] = 0;
        if (rest === undefined) return undefined;
      }
      return null;
    }

    const result = dfs(end, S.path.length);
    if (Array.isArray(result) && result.length) return result[0];
    return -1;
  }

  /**
   * Hinweis holen. Bei serverseitigen Runden zählt der Server den Hinweis und
   * liefert den nächsten Schritt; Gäste nutzen den lokalen Löser.
   */
  async function useHint() {
    if (S.finished || S.completed || S.hintPending) return;

    // Sperre den Button, solange die Anfrage läuft – sonst zählt ein
    // Doppelklick zwei Hinweise.
    S.hintPending = true;
    updateHud();
    try {
      let next = -1;
      if (!P.isGuest && S.serverLevels) {
        const token = await sessionToken();
        if (!token) {
          P.toast('Hinweis nicht verfügbar – bitte starte eine neue Runde.', 'error');
          return;
        }
        const res = await P.post('/blockfill-hint.php', {
          token: token,
          level: S.solved + 1,
          path: S.path.slice(),
        });
        if (!res || !res.ok) {
          P.toast((res && res.error) || 'Hinweis nicht verfügbar.', 'info');
          return;
        }
        next = res.cell;
        if (S.finished || S.completed) return;
      } else {
        next = findHint();
      }

      if (next < 0) {
        P.toast('Keine Lösung von hier – nimm zuerst Züge zurück.', 'info');
        return;
      }
      S.hints++;
      S.levelHints++;
      clearHint();
      S.hintCell = next;
      refresh();
      if (S.hintTimer) clearTimeout(S.hintTimer);
      S.hintTimer = setTimeout(() => { S.hintCell = -1; paintBoard(); }, 5000);
      saveSoon();
      P.toast('Der markierte Schritt gehört zu einer gültigen Lösung.', 'info');
    } finally {
      S.hintPending = false;
      updateHud();
    }
  }

  // ------------------------------------------------------------------ Level

  function loadPuzzle(puzzle) {
    S.n = puzzle.n;
    S.cellSet = puzzle.set;
    S.cells = puzzle.cells;
    S.start = puzzle.start;
    // Der Lösungsweg bleibt bei Server-Runden auf dem Server.
    S.solution = Array.isArray(puzzle.path) ? puzzle.path.slice() : null;
    S.levelHints = 0;
    S.deg = new Uint8Array(S.n * S.n);
    S.cells.forEach((idx) => { S.deg[idx] = shapeDegree(idx, S.cellSet, S.n); });

    S.completed = false;
    S.badEnd = false;
    S.deadEnd = false;
    S.endCell = -1;
    S.levelTime = 0;
    S.gen++;
    clearFillFx();

    setPath([S.start]);
    buildBoard();
    paintBoard();
    updateProgress();
    updateHud();
    updateMessage();
    Result.hide();
  }

  /** Wartet auf das Session-Token (der Start läuft asynchron). */
  async function sessionToken() {
    if (S.tokenPromise) {
      try { await S.tokenPromise; } catch (err) { /* ohne Token */ }
    }
    return S.token;
  }

  /** Nächstes Level: Gäste lokal, angemeldete Spieler vom Server. */
  async function puzzleForLevel(index) {
    if (P.isGuest) return generatePuzzle(S.difficulty);
    if (!(await sessionToken())) return null;

    // Linie des vorigen Levels mitschicken: damit kann der Server den
    // Fortschritt fürs Fortsetzen prüfen und merken.
    const payload = { token: S.token, level: index };
    if (index > 1) {
      const prev = S.levelLog.find((entry) => entry.level === index - 1);
      if (prev) payload.path = prev.path;
    }

    const res = await P.post('/blockfill-level.php', payload);
    if (!res || !res.ok) {
      P.toast((res && res.error) || 'Level konnte nicht geladen werden.', 'error');
      return null;
    }
    const set = new Uint8Array(res.n * res.n);
    res.cells.forEach((idx) => { set[idx] = 1; });
    return { n: res.n, set: set, cells: res.cells, start: res.start };
  }

  async function nextLevel() {
    if (S.daily && S.solved >= S.dailyLevels) {
      finishRound('daily');
      return;
    }
    let puzzle = await puzzleForLevel(S.solved + 1);
    if (!puzzle) {
      // Kein Server-Level (z. B. offline): lokal weiterspielen, ohne Wertung.
      S.serverLevels = false;
      puzzle = generatePuzzle(S.difficulty);
    }
    loadPuzzle(puzzle);
    startTimer();
    saveSoon();
  }

  function completePuzzle() {
    if (S.completed) return;
    S.completed = true;
    const completedLevel = S.solved + 1;

    S.levelLog.push({
      level: completedLevel,
      path: S.path.slice(),
    });

    // Sterne wie der Server: nur die Hinweise dieses Levels zählen.
    const stars = S.levelHints === 0 ? 3 : (S.levelHints <= 2 ? 2 : 1);

    S.totalStars += stars;
    if (stars === 3) S.perfect++;
    S.solved++;
    S.endCell = S.path[S.path.length - 1];
    S.deadEnd = false;

    stopTimer();
    paintBoard();
    const dustShown = lineDust(S.path);
    updateProgress();
    updateHud();
    updateMessage();
    saveCompleted();

    // Der Ergebnis-Dialog wartet kurz, damit der Staub über der fertigen
    // Linie sichtbar ist, bevor die Abdunklung davor liegt. Ohne Staub
    // (Effekt aus, ruhiger Modus, reduzierte Bewegung) erscheint er sofort.
    const gen = S.gen;
    const reveal = (fn) => {
      const delay = dustShown > 0 && P.motionMs ? P.motionMs(GAME_KEY, 380, 0) : 0;
      if (delay > 0) {
        setTimeout(() => { if (gen === S.gen) fn(); }, delay);
        return;
      }
      fn();
    };

    // Daily: nach dem letzten Level automatisch werten.
    if (S.daily && S.solved >= S.dailyLevels) {
      reveal(() => { finishRound('daily'); });
      return;
    }

    const actions = [{
      label: 'Weiter – Level ' + (completedLevel + 1),
      variant: 'primary',
      onClick: nextLevel,
    }];
    if (!S.daily) {
      actions.push({ label: 'Runde beenden', onClick: () => finishRound('manual') });
    }

    reveal(() => {
      Result.show({
        gameKey: GAME_KEY,
        difficulty: S.difficulty,
        tone: 'win',
        kicker: 'Level geschafft',
        title: 'Level ' + completedLevel + ' gelöst!',
        subtitle: 'Die Linie ist vollständig und endet in einer Sackgasse.',
        stats: [
          { label: 'Sterne', value: repeatStars(stars) },
          { label: 'Felder', value: S.cells.length },
          { label: 'Züge', value: S.moves },
          { label: 'Zeit', value: P.formatTime(S.levelTime) },
        ],
        actions: actions,
        autoActions: false,
      });
    });
  }

  function repeatStars(n) {
    return '★'.repeat(n) + '☆'.repeat(3 - n);
  }

  // ------------------------------------------------------------------ Tägliche Challenge

  function dailyEntry(meta) {
    return meta && Array.isArray(meta.games) && meta.games.length ? meta.games[0] : null;
  }

  /** Banner im Spiel aktualisieren (Serie, Restzeit, Schwierigkeit). */
  function updateDailyBanner() {
    const banner = $('bf-daily-banner');
    if (!banner) return;
    banner.hidden = !S.daily;
    if (!S.daily) return;
    syncDiffButtons();

    const meta = S.dailyMeta;
    if (!meta) return;
    const entry = dailyEntry(meta);

    if (entry && Number.isFinite(Number(entry.levels)) && Number(entry.levels) > 0) {
      S.dailyLevels = Math.max(1, Math.min(20, Number(entry.levels)));
    }

    const streak = $('bf-daily-streak');
    if (streak && meta.streak) streak.textContent = String(meta.streak.current || 0);

    const cd = $('bf-daily-countdown');
    if (cd && Number.isFinite(Number(meta.ends_in))) {
      cd.setAttribute('data-ends-in', String(meta.ends_in));
      cd.textContent = P.formatRemaining(meta.ends_in);
    }

    const diff = $('bf-daily-diff');
    if (diff && entry && DIFFS[entry.difficulty]) diff.textContent = DIFFS[entry.difficulty].label;

    const levelEl = $('bf-daily-level');
    if (levelEl) {
      const shown = S.completed ? S.solved : S.solved + 1;
      levelEl.textContent = String(Math.min(Math.max(1, shown), S.dailyLevels));
    }
    const levelsEl = $('bf-daily-levels');
    if (levelsEl) levelsEl.textContent = String(S.dailyLevels);

    updateHud();
  }

  async function loadDailyMeta() {
    if (P.isGuest) return null;
    const res = await P.get('/daily.php?game_key=' + encodeURIComponent(GAME_KEY));
    if (!res || !res.ok) return null;
    S.dailyMeta = res;
    updateDailyBanner();
    return res;
  }

  /** Hinweis, wenn für heute kein (weiterer) Versuch möglich ist. */
  function showDailyNotice(meta, finished) {
    const entry = dailyEntry(meta);
    let sub;
    if (finished) {
      const valueText = entry && entry.value_format === 'time'
        ? P.formatTime(Number(entry.score_value) || 0)
        : entry ? entry.score_value + ' Level' : '';
      sub = entry && entry.rank
        ? 'Dein heutiger Versuch ist gewertet: ' + valueText + ' · ' + entry.points + ' Punkte · Rang #' + entry.rank + '.'
        : 'Dein heutiger Versuch ist bereits gewertet.';
    } else {
      sub = 'Dein Versuch für heute ist bereits gestartet – ein Versuch pro Tag. Ohne Spielstand lässt er sich nicht fortsetzen.';
    }

    Result.show({
      gameKey: GAME_KEY,
      difficulty: S.difficulty,
      daily: true,
      tone: 'neutral',
      kicker: 'Tages-Challenge',
      title: 'Tages-Challenge',
      subtitle: 'Heute für alle dieselben Level · ein Versuch pro Tag',
      note: sub,
      actions: [{
        label: 'Normale Runde',
        onClick: () => startRun('medium'),
      }],
    });
  }

  // ------------------------------------------------------------------ Abschluss

  async function finishRound(reason) {
    if (S.finished || S.solved === 0) return;
    S.finished = true;
    S.completed = false;
    stopTimer();
    clearHint();
    P.clearSave(GAME_KEY).catch(() => {});
    paintBoard();
    updateHud();
    updateMessage();

    let awarded = null;
    const token = await sessionToken();
    S.tokenPromise = null;
    if (token && S.serverLevels && S.levelLog.length) {
      awarded = await P.submitResult(token, {
        levels: S.levelLog,
      });
      S.token = null;
    }

    let note = '';
    if (P.isGuest) {
      note = Result.guestNote({ localSave: true });
    } else if (!S.serverLevels) {
      note = 'Diese Runde lief ohne Serverprüfung – keine Punkte.';
    } else if (!awarded) {
      note = 'Die Wertung konnte nicht gespeichert werden.';
    }

    const isDaily = S.daily;
    const serverTime = awarded && awarded.daily_result && awarded.daily_result.value_format === 'time'
      ? Number(awarded.daily_result.score_value)
      : null;
    const timeText = Number.isFinite(serverTime) && serverTime > 0
      ? P.formatTime(serverTime)
      : P.formatTime(S.duration);

    const actions = isDaily
      ? [{ label: 'Normale Runde', onClick: () => startRun(S.difficulty) }]
      : [{ label: 'Neue Runde', variant: 'primary', onClick: () => startRun(S.difficulty) }];

    Result.show({
      gameKey: GAME_KEY,
      difficulty: S.difficulty,
      daily: isDaily,
      dailyRank: true,
      tone: isDaily ? 'win' : 'neutral',
      title: isDaily ? 'Tages-Challenge abgeschlossen' : 'Runde beendet',
      subtitle: isDaily
        ? S.solved + ' / ' + S.dailyLevels + ' Level · Zeit ' + timeText
        : S.solved + ' Level geschafft · ' + S.totalStars + ' Sterne',
      stats: isDaily
        ? [
            { label: 'Level', value: S.solved + ' / ' + S.dailyLevels },
            { label: 'Sterne', value: S.totalStars },
            { label: 'Zeit', value: timeText },
          ]
        : [
            { label: 'Level', value: S.solved },
            { label: 'Sterne', value: S.totalStars },
            { label: 'Hinweise', value: S.hints },
            { label: 'Zeit', value: P.formatTime(S.duration) },
          ],
      rewardHtml: Result.rewardHtml(awarded),
      note: note,
      quickStart: !isDaily && (P.isGuest || !!awarded),
      quickStartDelay: 350,
      quickStartReducedDelay: 90,
      actions: actions,
    });
  }

  // ------------------------------------------------------------------ Timer & Speichern

  function startTimer() {
    stopTimer();
    if (!S.started || S.finished) return;
    S.timerId = setInterval(() => {
      if (!S.started || S.finished) return;
      if (document.hidden || Result.isOpen()) return;
      S.duration++;
      S.levelTime++;
      updateHud();
      if (S.duration % 15 === 0) saveNow();
    }, 1000);
  }

  function stopTimer() {
    if (S.timerId) {
      clearInterval(S.timerId);
      S.timerId = null;
    }
  }

  function saveSoon() {
    if (S.saveTimerId) clearTimeout(S.saveTimerId);
    S.saveTimerId = setTimeout(saveNow, 600);
  }

  function baseState() {
    return {
      v: 2,
      started: true,
      finished: false,
      difficulty: S.difficulty,
      solved: S.solved,
      totalStars: S.totalStars,
      perfect: S.perfect,
      hints: S.hints,
      levelHints: S.levelHints,
      moves: S.moves,
      duration: S.duration,
      levelTime: S.levelTime,
      n: S.n,
      cells: S.cells.slice(),
      start: S.start,
      solution: S.solution ? S.solution.slice() : null,
      path: S.path.slice(),
      completed: S.completed,
      token: S.token || null,
      serverLevels: S.serverLevels,
      daily: S.daily,
      dailyLevels: S.dailyLevels,
      levelLog: S.levelLog,
    };
  }

  function saveNow() {
    if (!S.started || S.finished || !S.cellSet) return;
    if (Result.isOpen() && !S.completed) return;
    P.saveGame(GAME_KEY, baseState()).catch(() => {});
  }

  function saveCompleted() {
    if (!S.started) return;
    P.saveGame(GAME_KEY, baseState()).catch(() => {});
  }

  // ------------------------------------------------------------------ Start

  function beginSession(extra) {
    S.token = null;
    S.tokenPromise = null;
    if (P.isGuest) return;
    const my = P.startSession(GAME_KEY, S.difficulty, extra).catch(() => null);
    S.tokenPromise = my;
    my.then((token) => {
      if (S.tokenPromise === my) S.token = token;
    });
  }

  /**
   * Offenen Tagesversuch wieder aufnehmen: geprüfte Level kommen vom Server.
   * Fehlt der lokale Spielstand, wird ab dem nächsten ungelösten Level
   * weitergespielt; Zeit und Hinweise zählen weiter ab dem ersten Start.
   */
  async function resumeDailyProgress() {
    const token = await sessionToken();
    if (!token) return false;

    const res = await P.post('/blockfill-level.php', { token: token, level: 1 });
    if (!res || !res.ok) return false;

    const done = (Array.isArray(res.done) ? res.done : [])
      .filter((path) => Array.isArray(path) && path.length);
    if (!done.length) return false;

    const hints = res.hints && typeof res.hints === 'object' ? res.hints : {};
    S.levelLog = done.map((path, i) => ({ level: i + 1, path: path.slice() }));
    S.solved = S.levelLog.length;
    S.hints = 0;
    S.perfect = 0;
    S.totalStars = 0;
    S.levelLog.forEach((entry) => {
      const used = Math.max(0, parseInt(hints[entry.level], 10) || 0);
      const stars = used === 0 ? 3 : (used <= 2 ? 2 : 1);
      S.hints += used;
      S.totalStars += stars;
      if (stars === 3) S.perfect++;
    });

    updateHud();
    updateProgress();
    P.toast('Tages-Challenge fortgesetzt – Level ' + (S.solved + 1) + '.', 'info');
    return true;
  }

  function startWithGate(difficulty, daily) {
    const begin = function () { startRun(difficulty, daily); };
    if (P.startGate) P.startGate(begin, { daily: !!daily });
    else begin();
  }

  async function startRun(difficulty, daily) {
    if (P.hideStartGate) P.hideStartGate();
    if (S.saveTimerId) { clearTimeout(S.saveTimerId); S.saveTimerId = null; }
    stopTimer();
    P.clearSave(GAME_KEY).catch(() => {});

    S.difficulty = DIFFS[difficulty] ? difficulty : 'medium';
    S.daily = !!daily && !P.isGuest;
    S.dailyLevels = DAILY_LEVELS;
    S.dailyMeta = null;
    S.started = true;
    S.finished = false;
    S.solved = 0;
    S.totalStars = 0;
    S.perfect = 0;
    S.hints = 0;
    S.levelHints = 0;
    S.moves = 0;
    S.duration = 0;
    S.levelLog = [];
    S.serverLevels = !P.isGuest;

    beginSession(S.daily ? { daily: 1 } : undefined);

    if (S.daily) {
      // Ein Versuch pro Tag: ohne Token hat der Server den Start abgelehnt.
      const token = await sessionToken();
      if (!token) {
        S.started = false;
        updateDailyBanner();
        const meta = await loadDailyMeta();
        showDailyNotice(meta, false);
        return;
      }
      await resumeDailyProgress();
      updateDailyBanner();
      loadDailyMeta();
    } else {
      updateDailyBanner();
    }

    // Alle Level schon geschafft (z. B. nach einem Abbruch kurz vor dem Ende):
    // direkt werten, statt ein weiteres Level zu öffnen.
    if (S.daily && S.solved >= S.dailyLevels) {
      finishRound('daily');
      return;
    }

    let puzzle = await puzzleForLevel(S.solved + 1);
    if (!puzzle) {
      S.serverLevels = false;
      puzzle = generatePuzzle(S.difficulty);
    }
    loadPuzzle(puzzle);
    startTimer();
    saveSoon();
  }

  function resumeRun(state) {
    S.difficulty = DIFFS[state.difficulty] ? state.difficulty : 'medium';
    S.started = true;
    S.finished = false;
    S.solved = Math.max(0, Math.min(MAX_ROUND_LEVELS, parseInt(state.solved, 10) || 0));
    S.totalStars = Math.max(0, parseInt(state.totalStars, 10) || 0);
    S.perfect = Math.max(0, Math.min(S.solved, parseInt(state.perfect, 10) || 0));
    S.hints = Math.max(0, parseInt(state.hints, 10) || 0);
    S.levelHints = Math.max(0, parseInt(state.levelHints, 10) || 0);
    S.moves = Math.max(0, parseInt(state.moves, 10) || 0);
    S.duration = Math.max(0, parseInt(state.duration, 10) || 0);
    S.levelLog = Array.isArray(state.levelLog) ? state.levelLog : [];
    S.serverLevels = !P.isGuest && !!state.serverLevels;
    S.daily = !P.isGuest && !!state.daily;
    S.dailyLevels = Math.max(1, Math.min(20, parseInt(state.dailyLevels, 10) || DAILY_LEVELS));

    // Ein alter Daily-Spielstand kann mehr als die feste Levelzahl enthalten.
    // Für die neue Wertung zählen nur die ersten Level.
    if (S.daily) {
      S.solved = Math.min(S.solved, S.dailyLevels);
      S.levelLog = S.levelLog.slice(0, S.dailyLevels);
    }

    // Gespeicherte Serversitzung weiterverwenden – sonst gehören die Level
    // nicht mehr zu den serverseitig erzeugten.
    if (typeof state.token === 'string' && state.token) {
      S.token = state.token;
      S.tokenPromise = Promise.resolve(S.token);
    }

    // Alle Daily-Level bereits geschafft (z. B. nach Neuladen des Tabs):
    // sofort werten, statt ein viertes Level zu starten.
    if (S.daily && S.solved >= S.dailyLevels) {
      finishRound('daily');
      return;
    }

    const n = parseInt(state.n, 10);
    const cells = Array.isArray(state.cells) ? state.cells.map(Number) : [];
    // Server-Runden speichern keinen Lösungsweg – dann muss das Token passen.
    const solution = Array.isArray(state.solution) ? state.solution.map(Number) : null;
    const path = Array.isArray(state.path) ? state.path.map(Number) : [];
    const start = parseInt(state.start, 10);
    const validN = n >= 4 && n <= 10;
    const valid = validN && cells.length > 1
      && (solution === null ? !!(S.token && S.serverLevels) : solution.length === cells.length)
      && cells.every((i) => Number.isInteger(i) && i >= 0 && i < n * n)
      && (!solution || solution.every((i) => cells.indexOf(i) !== -1))
      && Number.isInteger(start) && cells.indexOf(start) !== -1
      && path.length > 0 && path[0] === start
      && path.every((i) => cells.indexOf(i) !== -1)
      && path.every((i, k) => k === 0 || isAdjacentOn(path[k - 1], i, n))
      && (new Set(path)).size === path.length;

    if (!valid) {
      // Alter/defekter Spielstand → mit dem aktuellen Level neu generieren.
      S.solved = Math.min(S.solved, MAX_ROUND_LEVELS);
      loadPuzzle(generatePuzzle(S.difficulty));
    } else {
      const set = new Uint8Array(n * n);
      cells.forEach((i) => { set[i] = 1; });
      loadPuzzle({ n: n, set: set, cells: cells, start: start, path: solution });
      setPath(path);
      if (path.length >= cells.length) {
        if (shapeDegree(path[path.length - 1], set, n) === 1) {
          // Bereits abgeschlossen gespeichert → weiter zum nächsten Level
          // bzw. bei der Daily sofort werten.
          if (S.daily && S.solved >= S.dailyLevels) {
            finishRound('daily');
          } else {
            nextLevel();
          }
        } else {
          S.badEnd = true;
          S.endCell = path[path.length - 1];
        }
      }
      S.levelTime = Math.max(0, parseInt(state.levelTime, 10) || 0);
      refresh();
    }

    startTimer();
    saveSoon();
    updateDailyBanner();
    if (S.daily) loadDailyMeta();
  }

  // ------------------------------------------------------------------ Eingaben

  /**
   * Zelle unter den Zeigerkoordinaten ermitteln.
   *
   * Wichtig für Touch: Browser setzen beim Antippen einen impliziten
   * Pointer-Capture auf das Startfeld. Dadurch bleibt `e.target` bei allen
   * folgenden pointermove-Events das Startfeld – die Linie ließ sich auf dem
   * Handy deshalb nur durch Antippen einzelner Felder verlängern.
   * Über elementFromPoint kommen wir immer an die Zelle unter dem Finger.
   */
  function cellFromPoint(x, y) {
    const el = document.elementFromPoint(x, y);
    const cell = el && el.closest ? el.closest('.bf-cell') : null;
    if (!cell || !cell.closest('#bf-board')) return -1;
    const idx = parseInt(cell.dataset.idx, 10);
    return Number.isFinite(idx) ? idx : -1;
  }

  /**
   * Linie zur Zielzelle ziehen. Bei schnellen Wischbewegungen werden Zellen
   * übersprungen – liegt das Ziel in derselben Zeile/Spalte, werden die
   * Zwischenfelder Schritt für Schritt nachgezogen.
   */
  function drawTowards(target) {
    const end = S.path[S.path.length - 1];
    if (target === end) return;

    if (S.path.indexOf(target) >= 0 || isAdjacent(end, target)) {
      extendTo(target);
      return;
    }

    const n = S.n;
    const er = Math.floor(end / n), ec = end % n;
    const tr = Math.floor(target / n), tc = target % n;
    if (er !== tr && ec !== tc) return; // diagonal/fern → ignorieren

    const dr = Math.sign(tr - er), dc = Math.sign(tc - ec);
    let r = er, c = ec, guard = 0;
    while ((r !== tr || c !== tc) && guard++ < n) {
      r += dr;
      c += dc;
      if (!extendTo(r * n + c)) break;
    }
  }

  const boardEl = $('bf-board');

  boardEl.addEventListener('pointerdown', (e) => {
    if (S.finished || S.completed || Result.isOpen()) return;
    const idx = cellFromPoint(e.clientX, e.clientY);
    if (idx < 0) return;
    S.drawing = true;
    S.lastPointerCell = idx;
    extendTo(idx);
    e.preventDefault();
  });

  boardEl.addEventListener('pointermove', (e) => {
    if (!S.drawing || S.finished || S.completed) return;
    const idx = cellFromPoint(e.clientX, e.clientY);
    if (idx < 0 || idx === S.lastPointerCell) return;
    S.lastPointerCell = idx;

    // Beim Zurückziehen über die eigene Linie wird ein Schritt rückgängig gemacht.
    const prev = S.path[S.path.length - 2];
    if (idx === prev) {
      undo();
      return;
    }
    drawTowards(idx);
  });

  function endDrawing() {
    S.drawing = false;
    S.lastPointerCell = -1;
  }
  // Auf window hören: durch den Pointer-Capture kommen up/cancel teils
  // nicht mehr am Brett an, wenn der Finger es verlässt.
  window.addEventListener('pointerup', endDrawing);
  window.addEventListener('pointercancel', endDrawing);
  boardEl.addEventListener('pointerup', endDrawing);
  boardEl.addEventListener('pointercancel', endDrawing);

  document.addEventListener('keydown', (e) => {
    if (e.ctrlKey || e.metaKey || e.altKey) return;
    if (Result.isOpen()) return;
    const tag = (e.target.tagName || '').toLowerCase();
    if (tag === 'input' || tag === 'textarea' || tag === 'select') return;

    if (e.key === 'z' || e.key === 'Z' || e.key === 'Backspace') {
      e.preventDefault();
      undo();
      return;
    }
    if (e.key === 'r' || e.key === 'R') {
      e.preventDefault();
      resetLevel();
      return;
    }

    const end = S.path[S.path.length - 1];
    const r = rowOf(end), c = colOf(end);
    const map = {
      ArrowUp: [-1, 0], ArrowDown: [1, 0], ArrowLeft: [0, -1], ArrowRight: [0, 1],
      w: [-1, 0], W: [-1, 0], s: [1, 0], S: [1, 0], a: [0, -1], A: [0, -1], d: [0, 1], D: [0, 1],
    };
    const d = map[e.key];
    if (!d) return;
    e.preventDefault();
    const nr = r + d[0], nc = c + d[1];
    if (nr < 0 || nc < 0 || nr >= S.n || nc >= S.n) return;
    extendTo(nr * S.n + nc);
  });

  $('bf-undo').addEventListener('click', undo);
  $('bf-hint').addEventListener('click', useHint);
  $('bf-reset').addEventListener('click', resetLevel);
  $('bf-finish').addEventListener('click', () => {
    if (S.solved === 0) {
      P.toast('Löse zuerst ein Level, um die Runde zu beenden.', 'info');
      return;
    }
    finishRound('manual');
  });

  $('bf-diff-group').addEventListener('click', async (e) => {
    const btn = e.target.closest('.diff-btn');
    if (!btn || S.daily) return;
    const next = btn.dataset.diff;
    if (!DIFFS[next] || next === S.difficulty) return;
    if (S.solved > 0) {
      const ok = await P.confirm(
        'Schwierigkeit wechseln? Die laufende Runde startet neu (das aktuelle Ergebnis wird nicht eingereicht).',
        { title: 'Schwierigkeit wechseln', okLabel: 'Neu starten', cancelLabel: 'Weiter spielen' }
      );
      if (!ok) {
        syncDiffButtons();
        return;
      }
    }
    startRun(next);
  });

  document.addEventListener('visibilitychange', () => {
    if (document.hidden) saveNow();
  });
  window.addEventListener('resize', renderLine);

  // ------------------------------------------------------------------ Init

  (async function init() {
    let resumed = false;
    try {
      const state = await P.loadGame(GAME_KEY);
      if (state && state.v === 2 && state.started && !state.finished
          && (P.isGuest || (typeof state.token === 'string' && state.token))
          && (parseInt(state.solved, 10) || 0) < MAX_ROUND_LEVELS) {
        const lvl = (parseInt(state.solved, 10) || 0) + 1;
        const savedDailyLevels = Math.max(1, parseInt(state.dailyLevels, 10) || DAILY_LEVELS);
        const prompt = state.daily
          ? 'Deine gespeicherte Tages-Challenge (Level ' + Math.min(lvl, savedDailyLevels) + '/' + savedDailyLevels + ') wurde gefunden – fortsetzen?'
          : 'Dein gespeichertes Blockfill-Spiel (Level ' + lvl + ') wurde gefunden – fortsetzen?';
        const go = await P.confirm(
          prompt,
          { title: 'Spielstand gefunden', okLabel: 'Fortsetzen', cancelLabel: 'Neu beginnen' }
        );
        if (go) {
          resumeRun(state);
          resumed = true;
        } else {
          P.clearSave(GAME_KEY).catch(() => {});
        }
      }
    } catch (err) { /* ohne Spielstand neu starten */ }

    if (!resumed) {
      const wantsDaily = new URLSearchParams(window.location.search).get('daily') === '1';
      if (wantsDaily && !P.isGuest) {
        const meta = await P.get('/daily.php?game_key=' + encodeURIComponent(GAME_KEY));
        const entry = meta && meta.ok ? dailyEntry(meta) : null;
        if (entry && entry.finished) {
          showDailyNotice(meta, true);
          return;
        }
        // Offener Versuch: startRun() holt den Server-Fortschritt zurück.
        startWithGate(entry && entry.difficulty ? entry.difficulty : 'medium', true);
      } else {
        startWithGate(P.difficultyFromUrl(['easy', 'medium', 'hard'], 'medium'), false);
      }
    }
  })();
})();
