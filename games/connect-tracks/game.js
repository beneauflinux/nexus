/**
 * NEXUS Arcade – Gleiswerk (Connect Tracks)
 * ============================================================================
 * Ein offener Gleisweg von A nach B, sechs Formen, Randzahlen und drei Herzen.
 *
 * Angemeldete Spieler spielen gegen die Serverbank: Der Server kennt die
 * Lösung und prüft jeden Zug. Gäste spielen dieselbe Mechanik mit der
 * separaten lokalen Bank (4×4 bis 8×8) ohne Punkte und Rangliste.
 *
 * Vanilla JS · nutzt window.Platform und window.GameResult.
 */
(function () {
  'use strict';

  const root = document.querySelector('.gp-connect-tracks');
  if (!root) return;
  const P = window.Platform;
  if (!P) return;
  const Result = window.GameResult;
  const $ = function (id) { return document.getElementById(id); };

  const GAME_KEY = root.dataset.gameKey || 'connect-tracks';
  const HEARTS_MAX = 3;
  const MAX_LEVELS = 60;
  const DAILY_LEVELS = Math.max(1, parseInt(root.dataset.dailyLevels, 10) || 3);

  const N = 1, E = 2, S_BIT = 4, W = 8;
  const SHAPES = [3, 6, 12, 9, 5, 10, 0]; // NE, ES, SW, WN, NS, EW, leer
  const DIFFS = {
    easy: { label: 'Leicht' },
    medium: { label: 'Mittel' },
    hard: { label: 'Schwer' },
  };

  const S = {
    difficulty: 'medium',
    size: 5,
    puzzleId: 0,
    a: -1,
    b: -1,
    rows: [],
    cols: [],
    givens: {},
    solution: null,
    board: {},
    notes: new Set(),
    notesMap: {},
    mode: 'track',
    level: 1,
    solved: 0,
    hearts: HEARTS_MAX,
    levelMistakes: 0,
    levelResets: 0,
    totalMistakes: 0,
    totalResets: 0,
    points: 0,
    elapsed: 0,
    started: false,
    finished: false,
    levelSolved: false,
    pending: false,
    loading: false,
    daily: false,
    dailyLevels: DAILY_LEVELS,
    dailyMeta: null,
    server: !P.isGuest,
    token: null,
    seed: 0,
    gen: 0,
    drag: null,
    rotate: null,
    preview: null,
    cells: [],
    rowCountEls: [],
    colCountEls: [],
    timerId: null,
    saveTimerId: null,
  };

  function clamp(v, min, max) { return Math.max(min, Math.min(max, v)); }
  function randomSeed() { return (Math.random() * 0xFFFFFFFF) >>> 0; }

  function levelSeed(seed, level) {
    let x = (seed ^ (Math.imul(level + 1, 0x9E3779B9) >>> 0)) >>> 0;
    x ^= x >>> 16;
    x = Math.imul(x, 0x7FEB352D) >>> 0;
    x ^= x >>> 15;
    return x >>> 0;
  }

  function newRequestId() {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') return window.crypto.randomUUID();
    return Date.now().toString(36) + Math.random().toString(36).slice(2, 12);
  }

  function announce(text) {
    const el = $('gw-status');
    if (el) el.textContent = text;
  }

  function setMessage(text) {
    const box = $('gw-message');
    if (!box) return;
    if (!text) { box.hidden = true; box.textContent = ''; return; }
    box.hidden = false;
    box.textContent = text;
  }

  function shapeName(mask) {
    return { 3: 'Kurve Nordost', 6: 'Kurve Ost-Süd', 12: 'Kurve Süd-West', 9: 'Kurve West-Nord', 5: 'Gerade Nord-Süd', 10: 'Gerade Ost-West' }[mask] || 'Gleis';
  }

  function sizeForLevel(difficulty, level) {
    level = Math.max(1, level);
    if (difficulty === 'easy') return Math.min(8, 4 + Math.floor((level - 1) / 4));
    if (difficulty === 'hard') return Math.min(12, 6 + Math.floor((level - 1) / 2));
    return Math.min(10, 5 + Math.floor((level - 1) / 3));
  }

  function guestSizeForLevel(difficulty, level) {
    return Math.min(8, sizeForLevel(difficulty, level));
  }

  function adjacent(a, b) {
    const ar = Math.floor(a / S.size), ac = a % S.size;
    const br = Math.floor(b / S.size), bc = b % S.size;
    return Math.abs(ar - br) + Math.abs(ac - bc) === 1;
  }

  function bitBetween(from, to) {
    const fr = Math.floor(from / S.size), fc = from % S.size;
    const tr = Math.floor(to / S.size), tc = to % S.size;
    if (tr === fr - 1) return N;
    if (tc === fc + 1) return E;
    if (tr === fr + 1) return S_BIT;
    return W;
  }

  function opposite(bit) {
    return bit === N ? S_BIT : bit === S_BIT ? N : bit === E ? W : E;
  }

  function nextShape(mask) {
    const index = SHAPES.indexOf(Number(mask));
    return index < 0 ? SHAPES[0] : SHAPES[(index + 1) % SHAPES.length];
  }

  // Ein Schritt beim Ziehen: Das aktuelle Feld braucht die Öffnung zum
  // vorherigen Feld (prev) UND die zum nächsten. Ein einzelnes "dir" wäre
  // eine gerade Strecke und macht jede Kurve kaputt.
  function dragStep(from, to, prev) {
    const dir = bitBetween(from, to);
    const back = opposite(dir);
    const previous = prev >= 0 ? bitBetween(from, prev) : 0;
    return { dir: dir, back: back, fromMask: previous | dir, toMask: back };
  }

  function maskBits(mask) {
    return [N, E, S_BIT, W].filter(function (bit) { return mask & bit; });
  }

  function normalizeMasks(value) {
    const out = {};
    if (!value || typeof value !== 'object') return out;
    Object.keys(value).forEach(function (key) {
      const cell = Number(key);
      const mask = Number(value[key]);
      if (Number.isInteger(cell) && cell >= 0 && mask > 0) out[cell] = mask;
    });
    return out;
  }

  // ------------------------------------------------------------------ Brett

  function buildBoard() {
    const board = $('gw-board');
    if (!board) return;
    board.innerHTML = '';
    board.style.setProperty('--gw-n', String(S.size));
    S.cells = [];
    S.rowCountEls = [];
    S.colCountEls = [];

    for (let i = 0; i < S.size * S.size; i++) {
      const cell = document.createElement('button');
      cell.type = 'button';
      cell.className = 'gw-cell';
      cell.dataset.idx = String(i);
      cell.tabIndex = i === 0 ? 0 : -1;
      cell.style.gridColumn = String((i % S.size) + 1);
      cell.style.gridRow = String(Math.floor(i / S.size) + 1);
      board.appendChild(cell);
      S.cells.push(cell);
    }

    for (let r = 0; r < S.size; r++) {
      const el = document.createElement('span');
      el.className = 'gw-count gw-row-count';
      el.style.gridColumn = String(S.size + 1);
      el.style.gridRow = String(r + 1);
      el.setAttribute('aria-hidden', 'true');
      board.appendChild(el);
      S.rowCountEls.push(el);
    }
    for (let c = 0; c < S.size; c++) {
      const el = document.createElement('span');
      el.className = 'gw-count gw-col-count';
      el.style.gridColumn = String(c + 1);
      el.style.gridRow = String(S.size + 1);
      el.setAttribute('aria-hidden', 'true');
      board.appendChild(el);
      S.colCountEls.push(el);
    }
    const corner = document.createElement('span');
    corner.className = 'gw-count is-corner';
    corner.style.gridColumn = String(S.size + 1);
    corner.style.gridRow = String(S.size + 1);
    corner.setAttribute('aria-hidden', 'true');
    board.appendChild(corner);

    render();
  }

  function cellMask(cell) {
    if (S.givens[cell] !== undefined) return Number(S.givens[cell]);
    if (S.preview && S.preview.has(cell)) return Number(S.preview.get(cell));
    return Number(S.board[cell] || 0);
  }

  function trackSvg(mask) {
    const bits = maskBits(mask);
    if (!bits.length) return '';
    let d = '';
    bits.forEach(function (bit) {
      if (bit === N) d += 'M50 50L50 0';
      else if (bit === E) d += 'M50 50L100 50';
      else if (bit === S_BIT) d += 'M50 50L50 100';
      else if (bit === W) d += 'M50 50L0 50';
    });
    return '<svg class="gw-track" viewBox="0 0 100 100" aria-hidden="true" focusable="false"><path d="' + d + '"/></svg>';
  }

  function render() {
    const n = S.size;
    let trackCount = 0;

    for (let i = 0; i < n * n; i++) {
      const el = S.cells[i];
      if (!el) continue;
      const mask = cellMask(i);
      const fixed = S.givens[i] !== undefined;
      const endpoint = i === S.a || i === S.b;
      const note = S.notes.has(i) && mask === 0;
      if (mask > 0) trackCount++;
      el.className = 'gw-cell'
        + (fixed ? ' is-given' : '')
        + (endpoint ? ' is-endpoint' : '')
        + (S.levelSolved ? ' is-solved' : '');
      const ab = i === S.a ? 'A' : i === S.b ? 'B' : '';
      el.innerHTML = trackSvg(mask)
        + (ab ? '<span class="gw-ab" aria-hidden="true">' + ab + '</span>' : '')
        + (note ? '<span class="gw-note" aria-hidden="true">×</span>' : '');
      el.setAttribute(
        'aria-label',
        'Reihe ' + (Math.floor(i / n) + 1) + ', Spalte ' + (i % n + 1)
          + (ab ? ', ' + ab : '')
          + (fixed ? ', Vorgabe ' + shapeName(mask) : mask ? ', ' + shapeName(mask) : ', leer')
          + (note ? ', Notiz' : '')
      );
      el.setAttribute('aria-disabled', fixed ? 'true' : 'false');
    }

    const rowCounts = new Array(n).fill(0);
    const colCounts = new Array(n).fill(0);
    for (let i = 0; i < n * n; i++) {
      if (cellMask(i) > 0) {
        rowCounts[Math.floor(i / n)]++;
        colCounts[i % n]++;
      }
    }
    for (let r = 0; r < n; r++) {
      const el = S.rowCountEls[r];
      if (!el) continue;
      el.textContent = String(S.rows[r] || 0);
      el.className = 'gw-count gw-row-count'
        + (rowCounts[r] === Number(S.rows[r]) ? ' is-met' : '')
        + (rowCounts[r] > Number(S.rows[r]) ? ' is-over' : '');
    }
    for (let c = 0; c < n; c++) {
      const el = S.colCountEls[c];
      if (!el) continue;
      el.textContent = String(S.cols[c] || 0);
      el.className = 'gw-count gw-col-count'
        + (colCounts[c] === Number(S.cols[c]) ? ' is-met' : '')
        + (colCounts[c] > Number(S.cols[c]) ? ' is-over' : '');
    }

    const progress = $('gw-progress-label');
    if (progress) {
      progress.textContent = trackCount + ' Gleisfelder gesetzt · ' + S.solved + ' Rätsel gelöst';
    }
    updateHud();
  }

  function updateHud() {
    const time = $('gw-time');
    if (time) time.textContent = P.formatTime(S.elapsed || 0);
    const hearts = $('gw-hearts');
    if (hearts) hearts.textContent = '♥'.repeat(S.hearts) + '♡'.repeat(Math.max(0, HEARTS_MAX - S.hearts));
    const level = $('gw-level');
    if (level) level.textContent = String(S.level);
    const solved = $('gw-solved');
    if (solved) solved.textContent = String(S.solved);
    const badge = $('gw-level-badge');
    if (badge) badge.textContent = String(S.level);
    const diff = $('gw-diff-label');
    if (diff) diff.textContent = (DIFFS[S.difficulty] || DIFFS.medium).label + ' · ' + S.size + '×' + S.size;

    const finish = $('gw-finish');
    if (finish) {
      finish.disabled = S.finished || S.pending || S.loading || S.solved < 1 || (S.daily && S.solved < S.dailyLevels);
      finish.textContent = S.daily ? 'Tages-Challenge abschließen' : 'Runde beenden';
    }
    document.querySelectorAll('#gw-diff-group .diff-btn').forEach(function (btn) {
      const active = btn.dataset.diff === S.difficulty;
      btn.classList.toggle('active', active);
      btn.setAttribute('aria-pressed', active ? 'true' : 'false');
      btn.disabled = S.daily || S.pending || S.loading || S.finished;
    });
    document.querySelectorAll('#gw-mode-group .btn').forEach(function (btn) {
      const active = btn.dataset.mode === S.mode;
      btn.classList.toggle('active', active);
      btn.setAttribute('aria-pressed', active ? 'true' : 'false');
    });
  }

  function noteKey() { return String(S.puzzleId || 'local'); }

  function loadNotes() {
    S.notes = new Set((S.notesMap[noteKey()] || []).map(Number));
  }

  function saveNotes() {
    if (!S.puzzleId) return;
    S.notesMap[noteKey()] = Array.from(S.notes).sort(function (a, b) { return a - b; });
  }

  function toggleNote(cell) {
    if (S.givens[cell] !== undefined || S.finished || S.loading || S.pending) return;
    if (S.notes.has(cell)) S.notes.delete(cell);
    else S.notes.add(cell);
    saveNotes();
    render();
    saveSoon();
  }

  function applyPuzzle(puzzle, board, solution) {
    if (!puzzle) return false;
    clearRotation();
    S.size = parseInt(puzzle.size, 10) || 5;
    S.a = parseInt(puzzle.a, 10);
    S.b = parseInt(puzzle.b, 10);
    S.rows = (puzzle.rows || []).map(Number);
    S.cols = (puzzle.cols || []).map(Number);
    S.givens = {};
    (puzzle.givens || []).forEach(function (g) {
      S.givens[Number(g.cell)] = Number(g.mask);
    });
    S.board = normalizeMasks(board);
    S.solution = solution ? normalizeMasks(solution) : null;
    S.puzzleId = parseInt(puzzle.id, 10) || 0;
    S.preview = null;
    S.levelSolved = false;
    loadNotes();
    buildBoard();
    return true;
  }

  // ------------------------------------------------------------- Ziehen/Tippen

  function cellAtPoint(x, y) {
    const board = $('gw-board');
    const el = document.elementFromPoint(x, y);
    const cell = el && el.closest ? el.closest('.gw-cell') : null;
    if (!cell || !board || !board.contains(cell)) return -1;
    const idx = parseInt(cell.dataset.idx, 10);
    return Number.isInteger(idx) ? idx : -1;
  }

  function beginDrag(e) {
    if (S.finished || S.loading || S.pending || S.levelSolved) return;
    if (e.button !== undefined && e.button !== 0) return;
    const cell = cellAtPoint(e.clientX, e.clientY);
    if (cell < 0) return;
    // Ein weiterer Tipp auf dasselbe Feld soll die Drehung fortsetzen, nicht
    // abbrechen. Bei einem anderen Feld oder beim Ziehen wird sie verworfen.
    if (S.rotate && S.rotate.cell !== cell) cancelRotation();
    if (S.mode === 'note') {
      if (S.rotate) cancelRotation();
      e.preventDefault();
      toggleNote(cell);
      return;
    }
    e.preventDefault();
    S.drag = {
      start: cell,
      last: cell,
      prev: -1,
      changes: new Map(),
      moved: false,
      pointerId: e.pointerId,
      x: e.clientX,
      y: e.clientY,
    };
    const board = $('gw-board');
    if (board && board.setPointerCapture) {
      try { board.setPointerCapture(e.pointerId); } catch (err) { /* optional */ }
    }
  }

  function moveDrag(e) {
    const drag = S.drag;
    if (!drag) return;
    if (Math.abs(e.clientX - drag.x) + Math.abs(e.clientY - drag.y) > 6) drag.moved = true;
    if (!drag.moved) return;
    if (S.rotate) cancelRotation();
    e.preventDefault();
    const next = cellAtPoint(e.clientX, e.clientY);
    if (next < 0 || next === drag.last || !adjacent(drag.last, next)) return;
    if (drag.changes.has(next)) return;
    const nextGiven = S.givens[next];
    // Nicht in ein bereits belegtes, veränderbares Feld ziehen; sonst würde
    // eine gewachsene Strecke überschrieben. Vorgaben (A/B) bleiben erlaubt.
    if (nextGiven === undefined && Number(S.board[next] || 0) > 0) return;

    const step = dragStep(drag.last, next, drag.prev);
    const lastGiven = S.givens[drag.last];
    if (lastGiven !== undefined && !(lastGiven & step.dir)) return;
    if (nextGiven !== undefined && !(nextGiven & step.back)) return;

    if (lastGiven === undefined) {
      let fromMask = step.fromMask;
      if (drag.prev < 0) {
        const existing = Number(S.board[drag.last] || 0);
        if (existing) {
          fromMask = existing | step.dir;
          // Ein volles Gleis lässt sich nicht zu einem dritten Anschluss
          // erweitern; dann bleibt der Zug an dieser Stelle stehen.
          if (!SHAPES.includes(fromMask)) return;
        }
      }
      drag.changes.set(drag.last, fromMask);
    }
    if (nextGiven === undefined) drag.changes.set(next, step.toMask);
    drag.prev = drag.last;
    drag.last = next;
    S.preview = new Map(drag.changes);
    render();
  }

  function endDrag(e) {
    const drag = S.drag;
    if (!drag) return;
    S.drag = null;
    S.preview = null;
    if (e && e.pointerId !== undefined) {
      const board = $('gw-board');
      if (board && board.releasePointerCapture) {
        try { board.releasePointerCapture(e.pointerId); } catch (err) { /* optional */ }
      }
    }
    if (!drag.moved) {
      cycleCell(drag.start);
      return;
    }
    if (!drag.changes.size) { render(); return; }
    const cells = [];
    drag.changes.forEach(function (mask, cell) { cells.push({ cell: cell, mask: mask }); });
    const oldBoard = Object.assign({}, S.board);
    const oldHearts = S.hearts;
    applyOptimistic(cells);
    sendMove('set', cells, oldBoard, oldHearts);
  }

  function cancelDrag() {
    if (!S.drag) return;
    S.drag = null;
    S.preview = null;
    render();
  }

  // Tippen dreht die Form zunächst nur lokal. Erst eine kurze Pause
  // committet die gewählte Form. Sonst würde jeder Zwischenschritt der
  // Drehung als falscher Zug zählen und ein Herz kosten.
  function cycleCell(cell) {
    if (cell < 0 || S.givens[cell] !== undefined || S.finished || S.loading || S.pending || S.levelSolved) return;
    if (S.mode === 'note') { toggleNote(cell); return; }
    if (S.rotate && S.rotate.cell !== cell) cancelRotation();
    if (!S.rotate) {
      S.rotate = {
        cell: cell,
        oldBoard: Object.assign({}, S.board),
        oldHearts: S.hearts,
        oldMask: Number(S.board[cell] || 0),
        timer: null,
      };
    }
    const next = nextShape(S.board[cell]);
    S.notes.delete(cell);
    saveNotes();
    if (next === 0) delete S.board[cell];
    else S.board[cell] = next;
    render();
    if (S.rotate.timer) clearTimeout(S.rotate.timer);
    S.rotate.timer = setTimeout(function () {
      if (S.rotate && S.rotate.cell === cell) commitRotation();
    }, 450);
  }

  function clearRotation() {
    if (!S.rotate) return;
    if (S.rotate.timer) clearTimeout(S.rotate.timer);
    S.rotate = null;
  }

  function cancelRotation() {
    const rotate = S.rotate;
    if (!rotate) return;
    clearRotation();
    S.board = normalizeMasks(rotate.oldBoard);
    render();
  }

  function commitRotation() {
    const rotate = S.rotate;
    if (!rotate) return;
    clearRotation();
    const mask = Number(S.board[rotate.cell] || 0);
    if (mask === rotate.oldMask) { render(); return; }
    const oldBoard = normalizeMasks(rotate.oldBoard);
    if (!S.server) {
      localMove(mask ? 'set' : 'clear', [{ cell: rotate.cell, mask: mask }], oldBoard, rotate.oldHearts);
      return;
    }
    sendMove(mask ? 'set' : 'clear', [{ cell: rotate.cell, mask: mask }], oldBoard, rotate.oldHearts);
  }

  function applyOptimistic(cells) {
    cells.forEach(function (item) {
      if (S.givens[item.cell] !== undefined) return;
      if (item.mask > 0) S.board[item.cell] = item.mask;
      else delete S.board[item.cell];
      S.notes.delete(item.cell);
    });
    saveNotes();
    render();
  }

  // ------------------------------------------------------------------ Server

  function applyServerLevel(payload, epoch) {
    if (epoch !== S.gen) return false;
    if (!payload || !payload.ok || !payload.puzzle) return false;
    applyPuzzle(payload.puzzle, payload.board, null);
    S.level = parseInt(payload.level, 10) || 1;
    S.solved = parseInt(payload.solved_levels, 10) || 0;
    S.hearts = clamp(parseInt(payload.hearts, 10) || HEARTS_MAX, 0, HEARTS_MAX);
    S.levelMistakes = parseInt(payload.mistakes, 10) || 0;
    S.levelResets = parseInt(payload.resets, 10) || 0;
    S.totalMistakes = parseInt(payload.mistakes_total, 10) || S.levelMistakes;
    S.totalResets = parseInt(payload.resets_total, 10) || S.levelResets;
    S.daily = !!payload.daily;
    S.dailyLevels = clamp(parseInt(payload.daily_levels, 10) || DAILY_LEVELS, 1, 20);
    S.elapsed = Math.max(S.elapsed, parseInt(payload.elapsed, 10) || 0);
    S.started = true;
    S.levelSolved = false;
    setMessage('');
    updateDailyBanner();
    startTimer();
    saveSoon();
    return true;
  }

  async function loadServerLevel(levelNo) {
    if (!S.token) return false;
    const epoch = S.gen;
    S.loading = true;
    updateHud();
    let res = await P.post('/connect-tracks-level.php', { token: S.token, level: levelNo });
    if (epoch !== S.gen) return false;
    if ((!res || !res.ok) && levelNo !== 0) {
      // Ein fortgesetzter Spielstand steht serverseitig vielleicht schon im
      // nächsten Rätsel. Einmal den aktuellen Stand anfragen.
      res = await P.post('/connect-tracks-level.php', { token: S.token, level: 0 });
      if (epoch !== S.gen) return false;
    }
    S.loading = false;
    if (res && res.ok && res.finished) {
      // Die Runde ist serverseitig bereits vollständig (Daily nach drei
      // Rätseln oder Level 60). Zähler aus der Antwort übernehmen und
      // abschließen, auch wenn der lokale Spielstand hinterherhinkt.
      S.started = true;
      S.solved = Math.max(S.solved, parseInt(res.solved_levels, 10) || 0);
      S.daily = !!res.daily;
      if (S.daily) S.dailyLevels = clamp(parseInt(res.daily_levels, 10) || DAILY_LEVELS, 1, 20);
      if (res.summary) {
        S.totalMistakes = parseInt(res.summary.mistakes, 10) || S.totalMistakes;
        S.totalResets = parseInt(res.summary.resets, 10) || S.totalResets;
      }
      S.elapsed = Math.max(S.elapsed, parseInt(res.elapsed, 10) || 0);
      await finishRound();
      // Der Endstand wurde übernommen; resumeRun darf danach nicht in eine
      // neue Runde fallen. Das Ergebnis ist bereits sichtbar.
      return true;
    }
    if (!res || !res.ok) {
      const error = (res && res.error) || 'Rätsel konnte nicht geladen werden.';
      setMessage(error);
      P.toast(error, 'error');
      updateHud();
      return false;
    }
    return applyServerLevel(res, epoch);
  }

  function applyMoveResponse(res) {
    S.board = normalizeMasks(res.board);
    S.hearts = clamp(parseInt(res.hearts, 10) || 0, 0, HEARTS_MAX);
    S.levelSolved = !!res.solved;
    S.solved = parseInt(res.solved_levels, 10) || S.solved;
    S.points = parseInt(res.points_total, 10) || 0;
    if (res.summary) {
      S.totalMistakes = parseInt(res.summary.mistakes, 10) || 0;
      S.totalResets = parseInt(res.summary.resets, 10) || 0;
    }
    S.elapsed = Math.max(S.elapsed, parseInt(res.elapsed, 10) || 0);
    render();
    updateDailyBanner();
    saveSoon();
  }

  async function sendMove(action, cells, oldBoard, oldHearts) {
    if (S.finished || S.loading) return;
    if (!S.server) {
      localMove(action, cells, oldBoard, oldHearts);
      return;
    }
    if (!S.token) {
      setMessage('Die Spielsitzung ist nicht mehr verfügbar. Bitte starte eine neue Runde.');
      S.board = normalizeMasks(oldBoard);
      S.hearts = oldHearts;
      render();
      return;
    }
    const epoch = S.gen;
    S.pending = true;
    updateHud();
    const res = await P.post('/connect-tracks-move.php', {
      token: S.token,
      level: S.level,
      action: action,
      cells: cells,
      req: newRequestId(),
    });
    if (epoch !== S.gen) return;
    S.pending = false;
    if (!res || !res.ok) {
      S.board = normalizeMasks(oldBoard);
      S.hearts = oldHearts;
      render();
      P.toast((res && res.error) || 'Zug konnte nicht gespeichert werden.', 'error');
      updateHud();
      return;
    }

    applyMoveResponse(res);
    if (res.wrong) {
      flashWrong(res.wrong_cell);
      if (res.reset) {
        S.notes.clear();
        saveNotes();
        P.toast('Alle Herzen verbraucht – das Rätsel beginnt neu.', 'info');
        announce('Rätsel zurückgesetzt. Drei Herzen.');
      } else {
        P.toast('Falsche Richtung oder falsches Feld – noch ' + S.hearts + ' Herzen.', 'error');
        announce('Falscher Zug. Noch ' + S.hearts + ' Herzen.');
      }
    }
    if (res.reset && !res.wrong) {
      S.notes.clear();
      saveNotes();
      render();
    }

    if (res.solved) {
      S.levelSolved = true;
      S.notes.clear();
      saveNotes();
      render();
      P.toast('Rätsel gelöst!' + (res.award ? ' +' + res.award.points + ' Punkte' : ''), 'success');
      if (res.complete) {
        await finishRound();
      } else {
        const next = parseInt(res.next_level, 10) || (S.level + 1);
        const epoch = S.gen;
        setTimeout(function () {
          if (epoch === S.gen) loadServerLevel(next);
        }, P.motionMs ? P.motionMs(GAME_KEY, 650, 150) : 650);
      }
    }
  }

  // ------------------------------------------------------------------- Lokal

  function localMove(action, cells, oldBoard, oldHearts) {
    if (action === 'reset') {
      S.board = {};
      S.hearts = HEARTS_MAX;
      S.levelResets++;
      S.totalResets++;
      S.notes.clear();
      saveNotes();
      render();
      saveSoon();
      P.toast('Rätsel neu gestartet – drei Herzen.', 'info');
      return;
    }
    if (action === 'clear') {
      cells.forEach(function (item) {
        if (S.givens[item.cell] === undefined) delete S.board[item.cell];
      });
      render();
      saveSoon();
      return;
    }

    const solution = S.solution || {};
    const next = Object.assign({}, S.board);
    let wrong = -1;
    for (let i = 0; i < cells.length; i++) {
      const cell = cells[i].cell;
      const mask = cells[i].mask;
      if (S.givens[cell] !== undefined) continue;
      const target = Number(solution[cell] || 0);
      if (!target || (mask & ~target) !== 0) { wrong = cell; break; }
      next[cell] = mask;
    }
    if (wrong >= 0) {
      // Der optimistische Zug darf bei einem Fehler nicht stehen bleiben.
      // Server- und Gäste-Modus müssen hier dasselbe Brett zeigen.
      S.hearts = Math.max(0, (Number.isFinite(oldHearts) ? oldHearts : S.hearts) - 1);
      S.board = oldBoard && typeof oldBoard === 'object' ? normalizeMasks(oldBoard) : {};
      S.levelMistakes++;
      S.totalMistakes++;
      flashWrong(wrong);
      if (S.hearts <= 0) {
        S.board = {};
        S.hearts = HEARTS_MAX;
        S.levelResets++;
        S.totalResets++;
        S.notes.clear();
        saveNotes();
        render();
        P.toast('Alle Herzen verbraucht – das Rätsel beginnt neu.', 'info');
      } else {
        render();
        P.toast('Falsche Richtung oder falsches Feld – noch ' + S.hearts + ' Herzen.', 'error');
      }
      saveSoon();
      return;
    }

    S.board = next;
    cells.forEach(function (item) { S.notes.delete(item.cell); });
    saveNotes();
    render();

    const solved = localSolved();
    if (solved) {
      S.levelSolved = true;
      S.solved++;
      render();
      P.toast('Rätsel gelöst!', 'success');
      announce('Rätsel gelöst.');
      const epoch = S.gen;
      if (S.solved >= MAX_LEVELS) {
        setTimeout(function () { if (epoch === S.gen) finishRound(); }, P.motionMs ? P.motionMs(GAME_KEY, 500, 120) : 500);
      } else {
        setTimeout(function () { if (epoch === S.gen) loadLocalLevel(S.level + 1); }, P.motionMs ? P.motionMs(GAME_KEY, 650, 150) : 650);
      }
    } else {
      saveSoon();
    }
  }

  function localSolved() {
    const solution = S.solution || {};
    for (const key of Object.keys(solution)) {
      const cell = Number(key);
      if (S.givens[cell] !== undefined) continue;
      if (Number(S.board[cell] || 0) !== Number(solution[cell])) return false;
    }
    for (const key of Object.keys(S.board)) {
      if (!(Number(key) in solution) && Number(S.board[key]) > 0) return false;
    }
    return true;
  }

  function guestPool(size) {
    const bank = Array.isArray(window.CONNECT_TRACKS_GUEST_BANK) ? window.CONNECT_TRACKS_GUEST_BANK : [];
    let exact = bank.filter(function (p) { return Number(p.size) === size; });
    if (exact.length) return exact;
    let fallback = [];
    bank.forEach(function (p) {
      if (Number(p.size) <= size) fallback = bank.filter(function (q) { return Number(q.size) === Number(p.size); });
    });
    return fallback.length ? fallback : bank;
  }

  function loadLocalLevel(levelNo) {
    const pool = guestPool(guestSizeForLevel(S.difficulty, levelNo));
    if (!pool.length) {
      setMessage('Die lokale Rätselbank fehlt. Bitte die Seite neu laden.');
      return false;
    }
    const puzzle = pool[levelSeed(S.seed, levelNo) % pool.length];
    S.level = levelNo;
    S.hearts = HEARTS_MAX;
    S.levelMistakes = 0;
    S.levelResets = 0;
    S.levelSolved = false;
    S.started = true;
    applyPuzzle(puzzle, {}, puzzle.solution);
    setMessage('');
    render();
    startTimer();
    saveSoon();
    return true;
  }

  // ------------------------------------------------------------------ Züge UI

  function flashWrong(cell) {
    if (cell === null || cell === undefined) return;
    const el = S.cells[Number(cell)];
    if (!el) return;
    el.classList.add('is-wrong');
    const board = $('gw-board');
    if (board) {
      board.classList.remove('is-shake');
      void board.offsetWidth;
      board.classList.add('is-shake');
      setTimeout(function () { board.classList.remove('is-shake'); }, 380);
    }
    setTimeout(function () { el.classList.remove('is-wrong'); }, 440);
    if (navigator.vibrate) {
      try { navigator.vibrate(35); } catch (e) { /* optional */ }
    }
  }

  // ------------------------------------------------------------------ Daily

  function dailyEntry(meta) {
    if (!meta || !Array.isArray(meta.games)) return null;
    for (let i = 0; i < meta.games.length; i++) {
      if (meta.games[i] && meta.games[i].game_key === GAME_KEY) return meta.games[i];
    }
    return null;
  }

  async function loadDailyMeta() {
    if (P.isGuest) return null;
    const res = await P.get('/daily.php?game_key=' + encodeURIComponent(GAME_KEY));
    if (!res || !res.ok) return null;
    S.dailyMeta = res;
    updateDailyBanner();
    return res;
  }

  function updateDailyBanner() {
    const banner = $('gw-daily-banner');
    if (!banner) return;
    banner.hidden = !S.daily;
    if (!S.daily) return;
    const entry = dailyEntry(S.dailyMeta);
    if (entry && entry.levels) S.dailyLevels = clamp(parseInt(entry.levels, 10) || DAILY_LEVELS, 1, 20);
    const streak = $('gw-daily-streak');
    if (streak) streak.textContent = String((S.dailyMeta && S.dailyMeta.streak && S.dailyMeta.streak.current) || 0);
    const level = $('gw-daily-level');
    if (level) level.textContent = String(Math.min(S.solved + 1, S.dailyLevels));
    const levels = $('gw-daily-levels');
    if (levels) levels.textContent = String(S.dailyLevels);
    const countdown = $('gw-daily-countdown');
    if (countdown && S.dailyMeta && Number.isFinite(Number(S.dailyMeta.ends_in))) {
      countdown.setAttribute('data-ends-in', String(S.dailyMeta.ends_in));
      countdown.textContent = P.formatRemaining(S.dailyMeta.ends_in);
    }
    const diff = $('gw-daily-diff');
    if (diff) diff.textContent = (DIFFS[S.difficulty] || DIFFS.medium).label;
  }

  function showDailyNotice(meta, finished) {
    const entry = dailyEntry(meta);
    let note = 'Dein Versuch für heute ist bereits gestartet. Setze ihn über den Spielstand fort.';
    if (finished && entry && entry.rank) {
      note = 'Dein Versuch ist gewertet: ' + (entry.score_label || 'Zeit') + ' '
        + (entry.value_format === 'time' ? P.formatTime(Number(entry.score_value) || 0) : (entry.score_value || 0))
        + ' · ' + (entry.points || 0) + ' Punkte · Rang #' + entry.rank + '.';
    } else if (finished) {
      note = 'Dein Versuch für heute ist bereits gewertet.';
    }
    if (Result) {
      Result.show({
        gameKey: GAME_KEY,
        difficulty: S.difficulty,
        daily: true,
        tone: 'neutral',
        kicker: 'Tages-Challenge',
        title: 'Tages-Challenge',
        subtitle: 'Ein Versuch pro Tag · ' + S.dailyLevels + ' Rätsel',
        note: note,
        actions: [{
          label: 'Normale Runde',
          onClick: function () { startRun('medium', false); },
        }],
      });
    } else {
      setMessage(note);
    }
  }

  // ------------------------------------------------------------------ Runden

  function startWithGate(difficulty, daily) {
    const begin = function () { startRun(difficulty, daily); };
    if (P.startGate) P.startGate(begin, { daily: !!daily });
    else begin();
  }

  async function startRun(difficulty, daily) {
    if (P.hideStartGate) P.hideStartGate();
    clearRotation();
    S.gen++;
    const epoch = S.gen;
    stopTimer();
    if (S.saveTimerId) { clearTimeout(S.saveTimerId); S.saveTimerId = null; }
    P.clearSave(GAME_KEY).catch(function () {});
    S.difficulty = DIFFS[difficulty] ? difficulty : 'medium';
    S.daily = !!daily && !P.isGuest;
    S.dailyMeta = null;
    S.dailyLevels = DAILY_LEVELS;
    S.started = false;
    S.finished = false;
    S.pending = false;
    S.loading = false;
    S.level = 1;
    S.solved = 0;
    S.hearts = HEARTS_MAX;
    S.levelMistakes = 0;
    S.levelResets = 0;
    S.totalMistakes = 0;
    S.totalResets = 0;
    S.points = 0;
    S.elapsed = 0;
    S.token = null;
    S.board = {};
    S.givens = {};
    S.notes.clear();
    S.notesMap = {};
    S.preview = null;
    S.levelSolved = false;
    setMessage('');
    updateDailyBanner();
    updateHud();

    if (P.isGuest) {
      if (daily) P.toast('Die Tages-Challenge ist nur für angemeldete Spieler.', 'info');
      S.server = false;
      S.seed = randomSeed();
      S.started = true;
      loadLocalLevel(1);
      return;
    }

    S.server = true;
    if (S.daily) {
      const meta = await loadDailyMeta();
      if (epoch !== S.gen) return;
      const entry = dailyEntry(meta);
      if (entry && entry.finished) {
        S.started = false;
        showDailyNotice(meta, true);
        return;
      }
      if (entry && entry.difficulty && DIFFS[entry.difficulty]) S.difficulty = entry.difficulty;
      if (entry && entry.levels) S.dailyLevels = clamp(parseInt(entry.levels, 10) || DAILY_LEVELS, 1, 20);
      const token = await P.startSession(GAME_KEY, S.difficulty, { daily: true });
      if (epoch !== S.gen) return;
      if (!token) {
        S.started = false;
        showDailyNotice(meta, false);
        return;
      }
      S.token = token;
      S.started = true;
      updateDailyBanner();
      const ok = await loadServerLevel(0);
      if (epoch !== S.gen) return;
      if (!ok && !S.finished) {
        S.started = false;
        setMessage('Die Tages-Challenge konnte nicht geladen werden.');
      }
      return;
    }

    const token = await P.startSession(GAME_KEY, S.difficulty);
    if (epoch !== S.gen) return;
    if (!token) {
      S.server = false;
      S.seed = randomSeed();
      S.started = true;
      setMessage('Ohne Serverprüfung: Diese Runde läuft lokal und wird nicht gewertet.');
      loadLocalLevel(1);
      return;
    }
    S.token = token;
    S.started = true;
    loadServerLevel(1);
  }

  async function resumeRun(saved) {
    clearRotation();
    S.gen++;
    const epoch = S.gen;
    S.difficulty = DIFFS[saved.difficulty] ? saved.difficulty : 'medium';
    S.daily = !!saved.daily && !P.isGuest;
    S.dailyLevels = clamp(parseInt(saved.dailyLevels, 10) || DAILY_LEVELS, 1, 20);
    S.notesMap = saved.notes && typeof saved.notes === 'object' ? saved.notes : {};
    S.started = true;
    S.finished = false;
    S.server = !P.isGuest && !!saved.server;
    S.token = typeof saved.token === 'string' ? saved.token : null;
    S.elapsed = Math.max(0, parseInt(saved.elapsed, 10) || 0);
    setMessage('');

    if (S.server) {
      if (!S.token) return false;
      if (S.daily) await loadDailyMeta();
      if (epoch !== S.gen) return false;
      const ok = await loadServerLevel(0);
      if (epoch !== S.gen) return false;
      if (!ok) return false;
      if (S.daily) updateDailyBanner();
      return true;
    }

    if (saved.seed) S.seed = parseInt(saved.seed, 10) >>> 0;
    if (saved.puzzleId) {
      const bank = Array.isArray(window.CONNECT_TRACKS_GUEST_BANK) ? window.CONNECT_TRACKS_GUEST_BANK : [];
      const puzzle = bank.filter(function (p) { return Number(p.id) === Number(saved.puzzleId); })[0];
      if (puzzle) {
        S.level = clamp(parseInt(saved.level, 10) || 1, 1, MAX_LEVELS);
        S.hearts = clamp(parseInt(saved.hearts, 10) || HEARTS_MAX, 0, HEARTS_MAX);
        S.levelMistakes = Math.max(0, parseInt(saved.levelMistakes, 10) || 0);
        S.levelResets = Math.max(0, parseInt(saved.levelResets, 10) || 0);
        S.totalMistakes = Math.max(0, parseInt(saved.totalMistakes, 10) || 0);
        S.totalResets = Math.max(0, parseInt(saved.totalResets, 10) || 0);
        S.solved = Math.max(0, parseInt(saved.solved, 10) || 0);
        applyPuzzle(puzzle, saved.board || {}, puzzle.solution);
        S.levelSolved = !!saved.levelSolved;
        if (S.levelSolved) {
          loadLocalLevel(S.level + 1);
        }
        render();
        startTimer();
        saveSoon();
        return true;
      }
    }
    S.server = false;
    if (!S.seed) S.seed = randomSeed();
    return loadLocalLevel(clamp(parseInt(saved.level, 10) || 1, 1, MAX_LEVELS));
  }

  async function finishRound() {
    if (S.finished || S.pending || !S.started) return;
    if (S.rotate) cancelRotation();
    if (S.solved < 1) {
      P.toast('Löse zuerst ein Rätsel, um die Runde zu beenden.', 'info');
      return;
    }
    if (S.daily && S.solved < S.dailyLevels) {
      P.toast('Die Tages-Challenge umfasst ' + S.dailyLevels + ' Rätsel.', 'info');
      return;
    }
    stopTimer();
    S.finished = true;
    updateHud();
    if (!S.server || !S.token) {
      showResult(null);
      P.clearSave(GAME_KEY).catch(function () {});
      return;
    }
    const epoch = S.gen;
    S.pending = true;
    updateHud();
    const awarded = await P.submitResult(S.token, {});
    if (epoch !== S.gen) return;
    S.pending = false;
    if (!awarded) {
      const submitError = String(P.lastSubmitError || '');
      // Wie bei Kronendoku: Eine Daily mit einem zu schnellen Rätsel ist
      // endgültig nicht wertbar. Statt einer wiederholten Fehlermeldung gibt
      // es einen Ergebnisdialog mit dem Weg in eine normale Runde.
      if (S.daily && submitError.indexOf('unplausibles Rätsel') !== -1) {
        S.finished = true;
        S.token = null;
        stopTimer();
        updateHud();
        P.clearSave(GAME_KEY).catch(function () {});
        showDailyRejected();
        return;
      }
      S.finished = false;
      startTimer();
      updateHud();
      if (Result) {
        Result.show({
          gameKey: GAME_KEY,
          difficulty: S.difficulty,
          tone: 'neutral',
          kicker: 'Hinweis',
          title: 'Wertung nicht gesendet',
          subtitle: 'Die Runde ist noch offen.',
          note: submitError || 'Die Verbindung zum Server war nicht verfügbar. Deine Runde ist noch offen.',
          actions: [
            { label: 'Erneut versuchen', variant: 'primary', onClick: finishRound },
            { label: 'Spieleübersicht', href: P.url('games.php') },
          ],
          autoActions: false,
        });
      }
      return;
    }
    // Die Serverdauer ist bei der Wiederholung dieselbe wie beim ersten
    // Abschluss. So zeigt auch der zweite Ergebnisdialog exakt dieselbe Zeit.
    if (awarded.elapsed !== undefined) {
      S.elapsed = Math.max(0, parseInt(awarded.elapsed, 10) || 0);
    }
    showResult(awarded);
    P.clearSave(GAME_KEY).catch(function () {});
  }

  function showDailyRejected() {
    const message = 'Die Tages-Challenge enthält ein zu schnelles Rätsel und wird nicht gewertet. Für heute ist kein Ranglistenplatz möglich. Du kannst eine normale Runde starten.';
    if (!Result) {
      setMessage(message);
      return;
    }
    Result.show({
      gameKey: GAME_KEY,
      difficulty: S.difficulty,
      daily: true,
      tone: 'neutral',
      kicker: 'Tages-Challenge',
      title: 'Tages-Challenge nicht gewertet',
      subtitle: 'Ein Rätsel war zu schnell · kein Tagesbonus',
      note: message,
      actions: [
        { label: 'Normale Runde', variant: 'primary', onClick: function () { startRun('medium', false); } },
        { label: 'Spieleübersicht', href: P.url('games.php') },
      ],
      autoActions: false,
      dismissible: false,
    });
  }

  function showResult(awarded) {
    if (!Result) {
      setMessage('Runde beendet.');
      return;
    }
    const isDaily = S.daily;
    const dailyResult = awarded && awarded.daily_result ? awarded.daily_result : null;
    const resultTime = dailyResult && dailyResult.value_format === 'time'
      ? Math.max(0, parseInt(dailyResult.score_value, 10) || 0)
      : S.elapsed;
    const points = awarded
      ? (awarded.run_points !== undefined ? parseInt(awarded.run_points, 10) || 0 : parseInt(awarded.points, 10) || 0)
      : S.points;
    const xp = awarded
      ? (awarded.run_xp !== undefined ? parseInt(awarded.run_xp, 10) || 0 : parseInt(awarded.xp, 10) || 0)
      : 0;
    let reward = '';
    if (awarded) reward = Result.rewardHtml(Object.assign({}, awarded, { points: points, xp: xp }));
    let note = '';
    if (P.isGuest) note = Result.guestNote({ localSave: true });
    else if (!S.server) note = 'Diese Runde lief ohne Serverprüfung – keine Punkte.';

    const actions = [{
      label: 'Neue Runde',
      variant: 'primary',
      onClick: function () { startRun(isDaily ? 'medium' : S.difficulty, false); },
    }];
    if (isDaily) {
      actions.push({
        label: 'Normale Runde',
        onClick: function () { startRun('medium', false); },
      });
    }

    // Daily zeigt genau eine Zeit: den serverseitigen Tageswert. Die
    // gewöhnliche Zeit-Zeile und die Zeit im Untertitel entfallen dort, damit
    // dieselbe Dauer nicht doppelt im Ergebnis steht.
    const timeValue = dailyResult && dailyResult.value_format === 'time'
      ? P.formatTime(resultTime)
      : (isDaily ? String((dailyResult && dailyResult.score_value) || 0) : P.formatTime(resultTime));
    const stats = [
      { label: 'Rätsel', value: S.solved + (isDaily ? ' / ' + S.dailyLevels : '') },
      { label: 'Fehler', value: S.totalMistakes },
      { label: isDaily ? 'Tageswert' : 'Zeit', value: timeValue },
      { label: 'Punkte', value: points },
    ];
    Result.show({
      gameKey: GAME_KEY,
      difficulty: S.difficulty,
      daily: isDaily,
      tone: isDaily ? 'win' : 'neutral',
      title: isDaily ? 'Tages-Challenge abgeschlossen' : 'Runde beendet',
      subtitle: S.solved + (isDaily ? ' / ' + S.dailyLevels : '') + ' Rätsel · '
        + S.totalMistakes + ' Fehler',
      stats: stats,
      rewardHtml: reward,
      note: note,
      quickStart: !isDaily && (P.isGuest || !!awarded),
      quickStartDelay: 400,
      quickStartReducedDelay: 100,
      actions: actions,
    });
  }

  // ------------------------------------------------------------------ Timer

  function startTimer() {
    stopTimer();
    if (!S.started || S.finished) return;
    S.timerId = setInterval(function () {
      if (!S.started || S.finished || document.hidden) return;
      S.elapsed++;
      const el = $('gw-time');
      if (el) el.textContent = P.formatTime(S.elapsed);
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
    if (S.server && !S.token) return;
    saveNotes();
    const state = {
      v: 1,
      started: true,
      finished: false,
      server: S.server,
      token: S.token,
      difficulty: S.difficulty,
      daily: S.daily,
      dailyLevels: S.dailyLevels,
      level: S.level,
      solved: S.solved,
      elapsed: S.elapsed,
      notes: S.notesMap,
    };
    if (!S.server) {
      state.seed = S.seed;
      state.puzzleId = S.puzzleId;
      // Eine noch nicht committete Drehung darf nicht als Spielstand gelten.
      state.board = S.rotate ? S.rotate.oldBoard : S.board;
      state.hearts = S.hearts;
      state.levelMistakes = S.levelMistakes;
      state.levelResets = S.levelResets;
      state.totalMistakes = S.totalMistakes;
      state.totalResets = S.totalResets;
      state.levelSolved = S.levelSolved;
    }
    try { await P.saveGame(GAME_KEY, state); } catch (e) { /* optional */ }
  }

  // ------------------------------------------------------------------ Events

  function focusCell(cell) {
    if (cell < 0 || cell >= S.cells.length) return;
    S.cells.forEach(function (el, i) { el.tabIndex = i === cell ? 0 : -1; });
    S.cells[cell].focus();
  }

  function bindEvents() {
    const board = $('gw-board');
    if (board) {
      board.addEventListener('pointerdown', beginDrag);
      board.addEventListener('focusin', function (e) {
        const cell = e.target && e.target.closest ? e.target.closest('.gw-cell') : null;
        if (!cell) return;
        const idx = parseInt(cell.dataset.idx, 10);
        if (Number.isInteger(idx)) focusCell(idx);
      });
      board.addEventListener('keydown', function (e) {
        const cell = e.target && e.target.closest ? e.target.closest('.gw-cell') : null;
        if (!cell) return;
        const idx = parseInt(cell.dataset.idx, 10);
        if (!Number.isInteger(idx)) return;
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault();
          cycleCell(idx);
          return;
        }
        const r = Math.floor(idx / S.size), c = idx % S.size;
        let nr = r, nc = c;
        if (e.key === 'ArrowUp') nr = Math.max(0, r - 1);
        else if (e.key === 'ArrowDown') nr = Math.min(S.size - 1, r + 1);
        else if (e.key === 'ArrowLeft') nc = Math.max(0, c - 1);
        else if (e.key === 'ArrowRight') nc = Math.min(S.size - 1, c + 1);
        else return;
        e.preventDefault();
        focusCell(nr * S.size + nc);
      });
    }

    window.addEventListener('pointermove', moveDrag, { passive: false });
    window.addEventListener('pointerup', endDrag);
    window.addEventListener('pointercancel', cancelDrag);

    const reset = $('gw-reset');
    if (reset) reset.addEventListener('click', resetLevel);

    const finish = $('gw-finish');
    if (finish) finish.addEventListener('click', function () { finishRound(); });

    const diffGroup = $('gw-diff-group');
    if (diffGroup) {
      diffGroup.addEventListener('click', async function (e) {
        const btn = e.target.closest('.diff-btn');
        if (!btn || S.daily || btn.disabled || S.pending || S.loading) return;
        const next = btn.dataset.diff;
        if (!DIFFS[next] || next === S.difficulty) return;
        if (S.solved > 0 || Object.keys(S.board).length > 0 || S.notes.size > 0) {
          const ok = await P.confirm(
            'Schwierigkeit wechseln? Die laufende Runde startet neu. Bereits gutgeschriebene Rätsel-Belohnungen bleiben; die Runde selbst wird nicht erneut gewertet.',
            { title: 'Schwierigkeit wechseln', okLabel: 'Neu starten', cancelLabel: 'Weiter spielen' }
          );
          if (!ok) return;
        }
        startRun(next, false);
      });
    }

    const modeGroup = $('gw-mode-group');
    if (modeGroup) {
      modeGroup.addEventListener('click', function (e) {
        const btn = e.target.closest('[data-mode]');
        if (!btn) return;
        if (S.rotate) cancelRotation();
        S.mode = btn.dataset.mode === 'note' ? 'note' : 'track';
        updateHud();
      });
    }

    document.addEventListener('visibilitychange', function () {
      if (document.hidden) saveNow();
    });
    window.addEventListener('beforeunload', function () { saveNow(); });
  }

  async function resetLevel() {
    if (S.finished || S.pending || S.loading || S.levelSolved) return;
    if (S.rotate) cancelRotation();
    if (!Object.keys(S.board).length && S.hearts === HEARTS_MAX && !S.notes.size) {
      P.toast('Es gibt noch nichts zurückzusetzen.', 'info');
      return;
    }
    const ok = await P.confirm(
      'Rätsel neu starten? Alle Gleise und Notizen werden gelöscht, die Herzen aufgefüllt. Ein Reset startet nur dieses Rätsel neu; der +5-Bonus hängt nur von Fehlern ab. Für „Makellos“ zählt die Runde nur ohne Fehler und ohne Reset.',
      { title: 'Rätsel neu starten', okLabel: 'Neu starten', cancelLabel: 'Weiter spielen' }
    );
    if (!ok) return;
    const oldBoard = Object.assign({}, S.board);
    const oldHearts = S.hearts;
    S.board = {};
    S.notes.clear();
    saveNotes();
    if (!S.server) { localMove('reset', []); return; }
    render();
    sendMove('reset', [], oldBoard, oldHearts);
  }

  // -------------------------------------------------------------------- Init

  async function init() {
    bindEvents();
    render();
    updateHud();

    let resumed = false;
    const initEpoch = S.gen;
    try {
      const saved = await P.loadGame(GAME_KEY);
      if (initEpoch !== S.gen) return;
      const valid = saved && saved.v === 1 && saved.started && !saved.finished
        && (P.isGuest ? !saved.server : saved.server && typeof saved.token === 'string' && saved.token);
      if (valid) {
        const prompt = 'Dein gespeichertes Gleiswerk' + (saved.daily ? ' (Tages-Challenge)' : '')
          + ' – Rätsel ' + (parseInt(saved.level, 10) || 1) + ' – wurde gefunden. Fortsetzen?';
        const go = await P.confirm(prompt, {
          title: 'Spielstand gefunden',
          okLabel: 'Fortsetzen',
          cancelLabel: 'Neu beginnen',
        });
        if (initEpoch !== S.gen) return;
        if (go) resumed = await resumeRun(saved);
        else P.clearSave(GAME_KEY).catch(function () {});
      }
    } catch (e) { /* ohne Spielstand neu starten */ }

    if (resumed) return;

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
      startWithGate(entry && entry.difficulty ? entry.difficulty : 'medium', true);
    } else {
      if (wantsDaily && P.isGuest) P.toast('Die Tages-Challenge ist nur für angemeldete Spieler.', 'info');
      startWithGate(P.difficultyFromUrl(['easy', 'medium', 'hard'], 'medium'), false);
    }
  }

  if (typeof globalThis !== 'undefined' && globalThis.__CONNECT_TRACKS_TEST__ === true) {
    globalThis.__connectTracksTest = {
      state: S,
      applyPuzzle: applyPuzzle,
      localSolved: localSolved,
      localMove: localMove,
      nextShape: nextShape,
      dragStep: dragStep,
      levelSeed: levelSeed,
      sizeForLevel: sizeForLevel,
    };
  } else {
    init();
  }
})();
