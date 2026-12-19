/**
 * NEXUS Arcade – Minesweeper
 * ============================================================
 * Angemeldete Spieler starten über /api/start-game.php. Der Server erzeugt
 * Feld und Seed, speichert beides in der Session und gibt die Minenlage zum
 * Zeichnen zurück. Beim Abschluss prüft /api/submit-score.php Aufdeckungen und
 * Fahnen erneut gegen genau dieses Feld; die Zeit stammt aus der Session.
 *
 * Gäste spielen ein lokales Feld ohne Wertung. Vanilla JS, keine Abhängigkeiten.
 */
(function () {
  'use strict';

  const root = document.querySelector('.gp-minesweeper');
  if (!root) return;

  const P = window.Platform || {
    isGuest: true,
    post: async function () { return { ok: false }; },
    submitResult: async function () { return null; },
    saveGame: async function () { return false; },
    loadGame: async function () { return null; },
    clearSave: async function () {},
    toast: function () {},
    url: function (path) { return '/' + path; },
    formatTime: function (s) {
      s = Math.max(0, Math.floor(s));
      const m = Math.floor(s / 60), ss = String(s % 60).padStart(2, '0');
      return m + ':' + ss;
    },
  };
  const Result = window.GameResult;
  const $ = function (id) { return document.getElementById(id); };
  const GAME_KEY = 'minesweeper';
  const DIFF_LABELS = { easy: 'Leicht', medium: 'Mittel', hard: 'Schwer', boss: 'Boss' };
  const LS_BEST_PREFIX = 'nexus_minesweeper_best_';
  const LS_CONTROLS = 'nexus_minesweeper_controls';
  const TAP_WINDOW = 400;
  const FREE_HINTS = 3;

  function parseJsonAttr(name, fallback) {
    try {
      const parsed = JSON.parse(root.getAttribute(name) || '');
      return parsed && typeof parsed === 'object' ? parsed : fallback;
    } catch (e) { return fallback; }
  }

  const CONFIGS = parseJsonAttr('data-configs', {
    easy: { label: 'Leicht', rows: 9, cols: 9, mines: 10 },
    medium: { label: 'Mittel', rows: 12, cols: 12, mines: 24 },
    hard: { label: 'Schwer', rows: 16, cols: 16, mines: 40 },
    boss: { label: 'Boss', rows: 16, cols: 30, mines: 99 },
  });
  const serverBests = parseJsonAttr('data-bests', {});
  const BOSS_OWNED = root.getAttribute('data-boss-owned') === '1';
  const INITIAL_DIFF = root.getAttribute('data-initial-difficulty') || 'medium';

  const S = {
    diff: CONFIGS[INITIAL_DIFF] ? INITIAL_DIFF : 'medium',
    board: null,
    cells: [],
    token: null,
    phase: 'idle',          // idle | starting | running | over
    startedAt: 0,
    elapsed: 0,
    timerId: null,
    revealed: [],
    flags: [],
    mineHit: -1,
    showMines: false,
    submitted: false,
    flagMode: false,
    best: 0,
    focusIndex: 0,
    runSeq: 0,
    longPressTimer: null,
    longPressIndex: -1,
    suppressClick: false,
    controlMode: 'flag-mode',   // flag-mode | tap-flag
    tapIndex: -1,
    tapAt: 0,
    tapAddedFlag: false,
    lastTapRevealAt: 0,
    openTapIndex: -1,
    openTapAt: 0,
    lastSaveAt: 0,
    hintsUsed: 0,
    paidHints: 0,
    hintMarks: 0,
    hintPending: false,
    hintCell: -1,
    hintTimer: null,
  };

  const boardEl = $('ms-board');
  const statusEl = $('ms-status');
  const minesEl = $('ms-mines-left');
  const timeEl = $('ms-time');
  const bestEl = $('ms-best');
  const bossGoalEl = $('ms-boss-goal');
  const newBtn = $('ms-new');
  const hintBtn = $('ms-hint');
  const hintTextEl = $('ms-hint-text');
  const flagBtn = $('ms-flag-mode');
  const diffEl = $('ms-diff');
  const controlInputs = root.querySelectorAll('input[name="ms-control"]');

  function cfg() { return CONFIGS[S.diff] || CONFIGS.medium; }
  function label() { return DIFF_LABELS[S.diff] || cfg().label || 'Mittel'; }
  function fmt(seconds) { return P.formatTime ? P.formatTime(seconds) : String(seconds); }
  function bestKey() { return LS_BEST_PREFIX + S.diff; }

  function loadBest() {
    if (!P.isGuest) {
      S.best = Math.max(0, parseInt(serverBests[S.diff] || '0', 10) || 0);
      return;
    }
    try { S.best = Math.max(0, parseInt(localStorage.getItem(bestKey()) || '0', 10) || 0); }
    catch (e) { S.best = 0; }
  }

  function applyBests(bests) {
    if (!bests || typeof bests !== 'object') return;
    ['easy', 'medium', 'hard', 'boss'].forEach(function (key) {
      const value = parseInt(bests[key], 10);
      if (Number.isFinite(value) && value >= 0) serverBests[key] = value;
    });
    loadBest();
    updateHud();
  }

  // ---------------------------------------------------------------- Steuerung

  function loadControls() {
    try {
      const saved = localStorage.getItem(LS_CONTROLS);
      if (saved === 'tap-flag' || saved === 'flag-mode') S.controlMode = saved;
    } catch (e) { S.controlMode = 'flag-mode'; }
  }

  function storeControls() {
    try { localStorage.setItem(LS_CONTROLS, S.controlMode); } catch (e) {}
  }

  function isTapFlag() { return S.controlMode === 'tap-flag'; }

  function clearTapTracking() {
    S.tapIndex = -1;
    S.tapAt = 0;
    S.tapAddedFlag = false;
    S.openTapIndex = -1;
    S.openTapAt = 0;
  }

  function syncFlagButton() {
    if (!flagBtn) return;
    flagBtn.classList.toggle('active', S.flagMode);
    flagBtn.setAttribute('aria-pressed', S.flagMode ? 'true' : 'false');
    flagBtn.textContent = S.flagMode ? '🚩 Fahnenmodus: AN' : '🚩 Fahnenmodus';
  }

  function applyControls() {
    const tapFlag = isTapFlag();
    clearTapTracking();
    if (flagBtn) {
      flagBtn.hidden = tapFlag;
      syncFlagButton();
    }
    controlInputs.forEach(function (input) {
      input.checked = input.value === S.controlMode;
    });
    root.querySelectorAll('[data-ms-help]').forEach(function (el) {
      el.hidden = el.getAttribute('data-ms-help') !== S.controlMode;
    });
  }

  function setStatus(text) {
    if (statusEl) statusEl.textContent = text;
  }

  function updateHud() {
    const mines = S.board ? S.board.mines : cfg().mines;
    if (minesEl) minesEl.textContent = String(Math.max(0, mines - S.flags.length));
    if (timeEl) timeEl.textContent = fmt(S.elapsed);
    if (bestEl) bestEl.textContent = S.best > 0 ? fmt(S.best) : '–';
    if (bossGoalEl) bossGoalEl.hidden = S.diff !== 'boss';
    syncHintButton();
  }

  // ---------------------------------------------------------------- Hinweise

  /** Eindeutige ID für einen Hinweis-Request (idempotenter Retry). */
  function newHintRequestId() {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') {
      return window.crypto.randomUUID();
    }
    return 'hint-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10);
  }

  /** Serverseitige Hinweis-Zähler in den UI-Zustand übernehmen. */
  function applyHintMeta(meta) {
    if (!meta) return;
    if (meta.free_hints_used !== undefined) {
      const used = Number(meta.free_hints_used);
      if (!Number.isNaN(used)) S.hintsUsed = Math.max(0, Math.min(FREE_HINTS, used));
    }
    if (meta.paid_hints !== undefined) {
      const paid = Number(meta.paid_hints);
      if (!Number.isNaN(paid)) S.paidHints = Math.max(0, paid);
    }
    if (meta.hints_left !== undefined) {
      const marks = Number(meta.hints_left);
      if (!Number.isNaN(marks)) S.hintMarks = Math.max(0, marks);
    }
  }

  /** Beschriftung des Hinweis-Knopfs. */
  function hintLabel() {
    const freeHints = Math.max(0, FREE_HINTS - S.hintsUsed);
    if (freeHints > 0) return 'Hinweis (' + freeHints + ')';
    return S.hintMarks > 0 ? 'Tipp (' + S.hintMarks + ')' : 'Tipp kaufen';
  }

  function syncHintButton() {
    if (hintTextEl) hintTextEl.textContent = hintLabel();
    else if (hintBtn) hintBtn.textContent = hintLabel();
    if (hintBtn) {
      hintBtn.disabled = S.phase !== 'running' || S.hintPending;
      const freeHints = Math.max(0, FREE_HINTS - S.hintsUsed);
      hintBtn.setAttribute('aria-label', freeHints > 0
        ? 'Kostenloser Hinweis, noch ' + freeHints + ' übrig'
        : (S.hintMarks > 0 ? 'Tipp mit Marke, noch ' + S.hintMarks + ' Marken' : 'Tipp kaufen'));
    }
    if (newBtn) newBtn.disabled = S.hintPending;
    if (diffEl) {
      diffEl.querySelectorAll('[data-diff]').forEach(function (btn) {
        btn.disabled = S.hintPending;
      });
    }
  }

  function clearHintMark() {
    if (S.hintTimer) { clearTimeout(S.hintTimer); S.hintTimer = null; }
    S.hintCell = -1;
  }

  function markHintCell(index) {
    clearHintMark();
    S.hintCell = index;
    S.hintTimer = setTimeout(function () {
      S.hintTimer = null;
      S.hintCell = -1;
      render();
    }, 1800);
    render();
  }

  /** Erstes verdecktes sicheres Feld (für Gast-Hinweise lokal). */
  function pickSafeHiddenCell() {
    for (let i = 0; i < S.cells.length; i++) {
      const cell = S.cells[i];
      if (cell && !cell.mine && !cell.open && !cell.flag) return i;
    }
    return -1;
  }

  function updateDiffButtons() {
    if (!diffEl) return;
    diffEl.querySelectorAll('[data-diff]').forEach(function (btn) {
      const active = btn.getAttribute('data-diff') === S.diff;
      btn.classList.toggle('active', active);
      btn.setAttribute('aria-pressed', active ? 'true' : 'false');
    });
  }

  // ---------------------------------------------------------------- Timer

  function startTimer() {
    stopTimer();
    S.timerId = setInterval(function () {
      if (S.phase !== 'running') return;
      S.elapsed = Math.max(0, Math.floor((Date.now() - S.startedAt) / 1000));
      updateHud();
      if (Date.now() - S.lastSaveAt > 5000) saveNow();
    }, 250);
  }

  function stopTimer() {
    if (S.timerId) { clearInterval(S.timerId); S.timerId = null; }
  }

  // ---------------------------------------------------------------- Board

  function neighbors(index, rows, cols) {
    const row = Math.floor(index / cols), col = index % cols;
    const out = [];
    for (let dr = -1; dr <= 1; dr++) {
      for (let dc = -1; dc <= 1; dc++) {
        if (!dr && !dc) continue;
        const r = row + dr, c = col + dc;
        if (r >= 0 && r < rows && c >= 0 && c < cols) out.push(r * cols + c);
      }
    }
    return out;
  }

  function floodOpening(mineMap, numbers, rows, cols, start) {
    const seen = new Set([start]);
    const queue = [start];
    while (queue.length) {
      const index = queue.shift();
      if ((numbers[index] || 0) !== 0) continue;
      neighbors(index, rows, cols).forEach(function (next) {
        if (seen.has(next) || mineMap[next]) return;
        seen.add(next);
        queue.push(next);
      });
    }
    return Array.from(seen);
  }

  /** Lokales Feld für Gäste; gleiche Regeln wie der Server, ohne Wertung. */
  function localBoard(diff) {
    const c = CONFIGS[diff] || CONFIGS.medium;
    const rows = Math.max(5, parseInt(c.rows, 10) || 9);
    const cols = Math.max(5, parseInt(c.cols, 10) || 9);
    const total = rows * cols;
    const mines = Math.min(Math.max(1, parseInt(c.mines, 10) || 10), total - 1);
    const openingIndex = Math.floor(Math.random() * total);
    const openingRow = Math.floor(openingIndex / cols), openingCol = openingIndex % cols;
    const excluded = new Set();
    for (let dr = -1; dr <= 1; dr++) {
      for (let dc = -1; dc <= 1; dc++) {
        const r = openingRow + dr, cc = openingCol + dc;
        if (r >= 0 && r < rows && cc >= 0 && cc < cols) excluded.add(r * cols + cc);
      }
    }
    if (total - excluded.size < mines) excluded.clear();
    const candidates = [];
    for (let i = 0; i < total; i++) if (!excluded.has(i)) candidates.push(i);
    for (let i = candidates.length - 1; i > 0; i--) {
      const j = Math.floor(Math.random() * (i + 1));
      const tmp = candidates[i]; candidates[i] = candidates[j]; candidates[j] = tmp;
    }
    const mineMap = new Array(total).fill(0);
    for (let i = 0; i < mines; i++) mineMap[candidates[i]] = 1;
    const numbers = new Array(total).fill(0);
    for (let i = 0; i < total; i++) {
      if (mineMap[i]) continue;
      numbers[i] = neighbors(i, rows, cols).filter(function (n) { return mineMap[n]; }).length;
    }
    const opening = floodOpening(mineMap, numbers, rows, cols, openingIndex);
    return {
      difficulty: diff, rows: rows, cols: cols, mines: mines,
      safe_total: total - mines, mine_map: mineMap, numbers: numbers, opening: opening,
    };
  }

  function buildBoard() {
    if (!boardEl || !S.board) return;
    boardEl.innerHTML = '';
    boardEl.classList.toggle('ms-boss', S.diff === 'boss');
    boardEl.style.setProperty('--ms-cols', String(S.board.cols));
    boardEl.style.setProperty('--ms-rows', String(S.board.rows));
    boardEl.setAttribute('aria-rowcount', String(S.board.rows));
    boardEl.setAttribute('aria-colcount', String(S.board.cols));
    S.cells = S.board.mine_map.map(function (mine, i) {
      return { mine: !!mine, adj: parseInt(S.board.numbers[i], 10) || 0, open: false, flag: false };
    });
    S.revealed.forEach(function (i) { if (S.cells[i]) S.cells[i].open = true; });
    S.flags.forEach(function (i) { if (S.cells[i] && !S.cells[i].open) S.cells[i].flag = true; });

    for (let i = 0; i < S.cells.length; i++) {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'ms-cell';
      btn.dataset.i = String(i);
      btn.setAttribute('role', 'gridcell');
      btn.tabIndex = i === 0 ? 0 : -1;
      btn.addEventListener('click', function (e) { onCellClick(i, e); });
      btn.addEventListener('contextmenu', function (e) {
        e.preventDefault();
        clearTapTracking();
        toggleFlag(i);
      });
      btn.addEventListener('dblclick', function (e) {
        e.preventDefault();
        // Ein Doppeltipp wurde schon selbst als Aufdecken gewertet.
        if (Date.now() - S.lastTapRevealAt < 500) return;
        // Der Browser hat den Doppelklick erkannt: Im Fahnenmodus immer
        // aufdecken, auch wenn die zwei Klicks etwas langsamer waren.
        if (isTapFlag() && S.cells[i] && !S.cells[i].open) {
          if (S.cells[i].flag) toggleFlag(i);
          S.lastTapRevealAt = Date.now();
          reveal(i);
          return;
        }
        chord(i);
      });
      btn.addEventListener('keydown', function (e) { onCellKey(e, i); });
      btn.addEventListener('pointerdown', function (e) { onPointerDown(e, i); });
      btn.addEventListener('pointerup', clearLongPress);
      btn.addEventListener('pointercancel', clearLongPress);
      btn.addEventListener('pointerleave', clearLongPress);
      boardEl.appendChild(btn);
    }
    render();
  }

  function render() {
    if (!boardEl || !S.cells.length) return;
    const buttons = boardEl.children;
    for (let i = 0; i < S.cells.length; i++) {
      const cell = S.cells[i];
      const btn = buttons[i];
      if (!btn) continue;
      btn.className = 'ms-cell';
      if (cell.open) btn.classList.add('open');
      if (cell.flag) btn.classList.add('flag');
      if (cell.open && cell.mine) btn.classList.add('mine');
      if (S.showMines && cell.mine && !cell.open && !cell.flag) btn.classList.add('mine');
      if (S.showMines && cell.flag && !cell.mine) btn.classList.add('wrong-flag');
      if (i === S.mineHit) btn.classList.add('mine-hit');
      if (i === S.hintCell) btn.classList.add('is-hint');
      if (cell.open && !cell.mine && cell.adj > 0) btn.classList.add('n' + cell.adj);

      let text = '';
      if (cell.open && !cell.mine && cell.adj > 0) text = String(cell.adj);
      else if (S.showMines && cell.flag && !cell.mine) text = '✕';
      btn.textContent = text;

      const row = Math.floor(i / S.board.cols) + 1;
      const col = (i % S.board.cols) + 1;
      let state = 'verdeckt';
      if (cell.open) state = cell.mine ? 'Mine' : (cell.adj > 0 ? cell.adj + ' Minen in der Nähe' : 'leer');
      else if (cell.flag) state = 'Fahne';
      else if (S.showMines && cell.mine) state = 'Mine';
      btn.setAttribute('aria-label', 'Zeile ' + row + ', Spalte ' + col + ': ' + state);
      btn.setAttribute('aria-pressed', cell.flag ? 'true' : 'false');
      btn.tabIndex = i === S.focusIndex ? 0 : -1;
    }
  }

  function focusCell(index) {
    if (index < 0 || index >= S.cells.length) return;
    S.focusIndex = index;
    const btn = boardEl.children[index];
    if (btn) { btn.tabIndex = 0; btn.focus(); }
  }

  // ---------------------------------------------------------------- Spielzüge

  function onCellClick(index, e) {
    if (S.suppressClick) { S.suppressClick = false; return; }
    if (S.phase !== 'running' || S.hintPending) return;
    S.focusIndex = index;
    if (isTapFlag()) {
      tapCell(index, e ? e.detail : 1);
      return;
    }
    if (S.flagMode) toggleFlag(index);
    else reveal(index);
  }

  function onCellKey(e, index) {
    if (e.key === 'Enter' || e.key === ' ') {
      e.preventDefault();
      if (S.phase !== 'running') return;
      if ((S.flagMode && !isTapFlag()) || e.shiftKey) toggleFlag(index);
      else reveal(index);
      return;
    }
    if (e.key === 'f' || e.key === 'F') {
      e.preventDefault();
      toggleFlag(index);
      return;
    }
    const moves = { ArrowUp: [-1, 0], ArrowDown: [1, 0], ArrowLeft: [0, -1], ArrowRight: [0, 1] };
    const move = moves[e.key];
    if (!move) return;
    e.preventDefault();
    const row = Math.floor(index / S.board.cols), col = index % S.board.cols;
    const r = Math.max(0, Math.min(S.board.rows - 1, row + move[0]));
    const c = Math.max(0, Math.min(S.board.cols - 1, col + move[1]));
    focusCell(r * S.board.cols + c);
  }

  function onPointerDown(e, index) {
    if (S.phase !== 'running' || S.hintPending) return;
    if (isTapFlag()) return;
    if (e.pointerType !== 'touch' && e.pointerType !== 'pen') return;
    clearLongPress();
    S.longPressIndex = index;
    S.longPressTimer = setTimeout(function () {
      S.longPressTimer = null;
      if (S.longPressIndex !== index) return;
      S.suppressClick = true;
      toggleFlag(index);
      if (navigator.vibrate) { try { navigator.vibrate(20); } catch (err) {} }
    }, 450);
  }

  function clearLongPress() {
    if (S.longPressTimer) { clearTimeout(S.longPressTimer); S.longPressTimer = null; }
    S.longPressIndex = -1;
  }

  /**
   * Steuerung „Tippen = Fahne“: Der erste Tipp setzt oder entfernt die Fahne
   * sofort. Ein zweiter Tipp auf dasselbe Feld innerhalb des Doppeltipp-
   * Fensters macht den ersten Tipp rückgängig und deckt das Feld auf.
   * Ein Doppeltipp auf eine offene Zahl bleibt der Chord.
   */
  function tapCell(index, detail) {
    if (S.hintPending) return;
    const cell = S.cells[index];
    if (!cell) return;
    if (cell.open) {
      // Jeder Tipp auf ein offenes Feld beendet eine offene Doppelklick-Folge
      // auf einem verdeckten Feld.
      S.tapIndex = -1;
      S.tapAt = 0;
      S.tapAddedFlag = false;
      const now = Date.now();
      if (S.openTapIndex === index && now - S.openTapAt <= TAP_WINDOW) {
        S.openTapIndex = -1;
        S.openTapAt = 0;
        S.lastTapRevealAt = now;
        chord(index);
      } else {
        S.openTapIndex = index;
        S.openTapAt = now;
      }
      return;
    }

    const now = Date.now();
    const secondTap = S.tapIndex === index
      && (detail >= 2 || now - S.tapAt <= TAP_WINDOW);
    if (secondTap) {
      if (S.tapAddedFlag && cell.flag) toggleFlag(index);
      clearTapTracking();
      S.lastTapRevealAt = now;
      if (!S.cells[index].flag) reveal(index);
      return;
    }

    const hadFlag = cell.flag;
    toggleFlag(index);
    S.tapAddedFlag = !hadFlag && !!(S.cells[index] && S.cells[index].flag);
    S.tapIndex = index;
    S.tapAt = now;
  }

  function reveal(index) {
    if (S.phase !== 'running' || S.hintPending) return;
    const cell = S.cells[index];
    if (!cell || cell.open || cell.flag) return;

    const stack = [index];
    while (stack.length) {
      const i = stack.pop();
      const current = S.cells[i];
      if (!current || current.open || current.flag) continue;
      current.open = true;
      S.revealed.push(i);
      if (current.mine) { S.mineHit = i; break; }
      if (current.adj === 0) {
        neighbors(i, S.board.rows, S.board.cols).forEach(function (n) {
          if (!S.cells[n].open && !S.cells[n].flag && !S.cells[n].mine) stack.push(n);
        });
      }
    }

    if (S.mineHit >= 0) {
      render();
      finish(false);
      return;
    }
    render();
    updateHud();
    saveNow();
    if (safeOpenCount() >= S.board.safe_total) finish(true);
  }

  function toggleFlag(index) {
    if (S.phase !== 'running' || S.hintPending) return;
    const cell = S.cells[index];
    if (!cell || cell.open) return;
    if (cell.flag) {
      cell.flag = false;
      S.flags = S.flags.filter(function (i) { return i !== index; });
    } else {
      if (S.flags.length >= S.board.mines) {
        P.toast('Alle ' + S.board.mines + ' Fahnen sind gesetzt.', 'info');
        return;
      }
      cell.flag = true;
      S.flags.push(index);
    }
    render();
    updateHud();
    saveNow();
  }

  function chord(index) {
    if (S.phase !== 'running' || S.hintPending) return;
    const cell = S.cells[index];
    if (!cell || !cell.open || cell.adj <= 0) return;
    const around = neighbors(index, S.board.rows, S.board.cols);
    const flagged = around.filter(function (i) { return S.cells[i].flag; }).length;
    if (flagged !== cell.adj) return;
    around.forEach(function (i) {
      if (!S.cells[i].flag && !S.cells[i].open) reveal(i);
    });
  }

  async function useHint() {
    if (S.phase !== 'running' || S.hintPending) return;
    clearTapTracking();
    clearLongPress();

    // Gäste und tokenlose lokale Runden haben drei lokale kostenlose Hinweise.
    if (P.isGuest || !S.token) {
      const freeLeft = Math.max(0, FREE_HINTS - S.hintsUsed);
      if (freeLeft <= 0) {
        P.toast('Keine Tipp-Marken – kaufe Tipps im Punkte-Shop.', 'error');
        window.location.href = P.url('shop.php?tab=hints');
        return;
      }
      const freeIndex = pickSafeHiddenCell();
      if (freeIndex < 0) {
        P.toast('Kein verdecktes sicheres Feld mehr.', 'info');
        return;
      }
      S.hintsUsed++;
      P.toast('Hinweis geöffnet (' + Math.max(0, FREE_HINTS - S.hintsUsed) + ' übrig)', 'info');
      markHintCell(freeIndex);
      reveal(freeIndex);
      return;
    }

    S.hintPending = true;
    updateHud();
    const sessionToken = S.token;
    const requestId = newHintRequestId();
    const payload = {
      token: S.token,
      action: 'hint',
      revealed: S.revealed.slice(),
      flags: S.flags.slice(),
      request_id: requestId,
    };
    let res;
    try {
      try {
        res = await P.post('/minesweeper-hint.php', payload);
      } catch (firstError) {
        // Ein Retry mit derselben ID ist nach einem verlorenen Commit sicher.
        res = await P.post('/minesweeper-hint.php', payload);
      }
    } catch (e) {
      S.hintPending = false;
      updateHud();
      P.toast('Tipp nicht verfügbar. Bitte versuche es erneut.', 'error');
      return;
    }
    if (S.token !== sessionToken || S.phase !== 'running') {
      S.hintPending = false;
      updateHud();
      return;
    }
    if (!res || !res.ok) {
      S.hintPending = false;
      updateHud();
      if (res && /keine tipp-marken/i.test(String(res.error || ''))) {
        window.location.href = P.url('shop.php?tab=hints');
        return;
      }
      P.toast((res && res.error) || 'Tipp nicht verfügbar.', 'error');
      return;
    }

    applyHintMeta(res);
    S.hintPending = false;
    const index = parseInt(res.cell, 10);
    const cell = Number.isInteger(index) ? S.cells[index] : null;
    if (!cell || cell.mine) {
      updateHud();
      P.toast('Ungültige Tipp-Antwort.', 'error');
      return;
    }
    const cols = Math.max(1, parseInt(S.board && S.board.cols, 10) || 1);
    const hintRow = parseInt(res.row, 10) || (Math.floor(index / cols) + 1);
    const hintCol = parseInt(res.col, 10) || ((index % cols) + 1);
    if (cell.open) {
      // Das Feld wurde außerhalb dieser Anfrage schon geöffnet: Der Server
      // hat den Hinweis bereits verbucht, die Zähler oben sind übernommen.
      updateHud();
      P.toast('Hinweis geöffnet – Feld war bereits offen.', 'info');
      return;
    }
    if (cell.flag) toggleFlag(index);
    if (res.paid) {
      P.toast('Tipp geöffnet · Zeile ' + hintRow + ', Spalte ' + hintCol + ' · ' + S.hintMarks + ' Marken übrig', 'info');
    } else {
      P.toast('Hinweis geöffnet · Zeile ' + hintRow + ', Spalte ' + hintCol + ' (' + Math.max(0, FREE_HINTS - S.hintsUsed) + ' übrig)', 'info');
    }
    markHintCell(index);
    updateHud();
    reveal(index);
  }

  function safeOpenCount() {
    let n = 0;
    for (let i = 0; i < S.cells.length; i++) if (S.cells[i].open && !S.cells[i].mine) n++;
    return n;
  }

  // ---------------------------------------------------------------- Start / Ende

  async function startGame(diff) {
    if (diff === 'boss' && !BOSS_OWNED) {
      location.href = P.url('shop.php?tab=boss');
      return;
    }
    if (Result && Result.cancelQuickStart) Result.cancelQuickStart();
    if (!CONFIGS[diff]) diff = 'medium';
    const seq = ++S.runSeq;
    clearHintMark();
    S.hintsUsed = 0;
    S.paidHints = 0;
    S.hintMarks = 0;
    S.hintPending = false;
    S.diff = diff;
    S.phase = 'starting';
    S.board = null;
    S.cells = [];
    S.token = null;
    S.revealed = [];
    S.flags = [];
    S.mineHit = -1;
    S.showMines = false;
    S.submitted = false;
    S.elapsed = 0;
    S.focusIndex = 0;
    S.suppressClick = false;
    clearTapTracking();
    stopTimer();
    loadBest();
    updateDiffButtons();
    updateHud();
    if (boardEl) boardEl.innerHTML = '';
    setStatus(label() + ' wird vorbereitet …');

    let view = null;
    let token = null;
    if (!P.isGuest) {
      try {
        const res = await P.post('/start-game.php', { game_key: GAME_KEY, difficulty: diff });
        if (seq !== S.runSeq) return;
        if (res && res.ok && res.minesweeper) {
          view = res.minesweeper;
          token = res.token || null;
          applyHintMeta(res.minesweeper);
        } else {
          P.toast((res && res.error) || 'Server-Feld konnte nicht geladen werden – Runde ohne Wertung.', 'error');
        }
      } catch (e) {
        if (seq !== S.runSeq) return;
        P.toast('Server-Feld konnte nicht geladen werden – Runde ohne Wertung.', 'error');
      }
    }
    if (seq !== S.runSeq) return;
    if (!view) view = localBoard(diff);

    S.board = view;
    S.token = token;
    S.startedAt = Date.now();
    S.phase = 'running';
    S.revealed = [];
    S.flags = [];
    buildBoard();

    // Das sichere 3×3-Opening ist bereits aufgedeckt. Es ist ein Startfeld,
    // keine gelöste Runde; die Wertung prüft später alle sicheren Felder.
    (view.opening || []).forEach(function (i) {
      if (S.cells[i] && !S.cells[i].open) {
        S.cells[i].open = true;
        S.revealed.push(i);
      }
    });
    render();
    startTimer();
    updateHud();
    saveNow();
    setStatus(label() + ' · ' + view.cols + '×' + view.rows + ' · ' + view.mines + ' Minen'
      + (token ? '' : ' · ohne Wertung'));
    if (safeOpenCount() >= view.safe_total) finish(true);
  }

  async function finish(won) {
    if (S.phase !== 'running') return;
    S.phase = 'over';
    stopTimer();
    S.elapsed = Math.max(0, Math.floor((Date.now() - S.startedAt) / 1000));
    S.showMines = true;
    render();
    updateHud();

    const hadToken = !!S.token;
    let awarded = null;
    if (hadToken) {
      awarded = await P.submitResult(S.token, {
        revealed: S.revealed.slice(),
        flags: S.flags.slice(),
      });
      S.token = null;
    }

    if (P.isGuest) {
      if (won && (S.best === 0 || S.elapsed < S.best)) {
        S.best = S.elapsed;
        try { localStorage.setItem(bestKey(), String(S.best)); } catch (e) {}
      }
    } else if (awarded) {
      // Die Serverzeit ist die Bestzeit; sie kann einige Sekunden über der
      // Client-Uhr liegen, wenn die Seite zwischendurch im Hintergrund war.
      const serverTime = parseInt(awarded.score_value, 10);
      if (Number.isFinite(serverTime) && serverTime >= 0) S.elapsed = serverTime;
      if (awarded.bests) applyBests(awarded.bests);
    }
    updateHud();
    P.clearSave(GAME_KEY).catch(function () {});

    let note = '';
    if (P.isGuest) note = Result && Result.guestNote ? Result.guestNote({ localBest: true }) : 'Gastmodus: keine Wertung.';
    else if (!hadToken) note = 'Diese Runde lief ohne Serverprüfung – keine Punkte.';
    else if (!awarded) note = 'Die Wertung konnte nicht gespeichert werden.';
    else if (Number(awarded.assisted) === 1) note = 'Tipp-Hilfe: Bezahlte Hinweise zählen nicht für Bestzeit und Rangliste.';

    setStatus(won
      ? 'Feld geräumt in ' + fmt(S.elapsed) + ' · ' + S.flags.length + ' Fahnen'
      : 'Mine getroffen nach ' + fmt(S.elapsed) + ' · neues Feld starten');

    if (Result && Result.show) {
      Result.show({
        gameKey: GAME_KEY,
        difficulty: S.diff,
        daily: false,
        tone: won ? 'win' : 'loss',
        title: won ? 'Feld geräumt!' : 'Mine getroffen!',
        subtitle: label() + ' · ' + fmt(S.elapsed) + ' · ' + S.flags.length + ' Fahnen',
        stats: [
          { label: 'Zeit', value: fmt(S.elapsed) },
          { label: 'Fahnen', value: S.flags.length },
          { label: 'Aufgedeckt', value: S.revealed.length + ' / ' + S.board.safe_total },
          { label: 'Bestzeit', value: S.best > 0 ? fmt(S.best) : '–' },
        ],
        rewardHtml: Result.rewardHtml ? Result.rewardHtml(awarded) : '',
        note: note,
        quickStart: P.isGuest || !!awarded,
        quickStartDelay: 350,
        quickStartReducedDelay: 90,
        actions: [
          { label: 'Neues Feld', variant: 'primary', onClick: function () { startGame(S.diff); } },
          { label: 'Schwierigkeit wählen', onClick: function () {
            const active = diffEl && diffEl.querySelector('.diff-btn.active');
            if (active) active.focus();
          } },
        ],
      });
    }
  }

  // ---------------------------------------------------------------- Speichern

  function saveNow() {
    if (!S.board || S.phase !== 'running') return;
    S.lastSaveAt = Date.now();
    P.saveGame(GAME_KEY, {
      diff: S.diff,
      token: S.token,
      board: S.board,
      revealed: S.revealed.slice(),
      flags: S.flags.slice(),
      hintsUsed: S.hintsUsed,
      startedAt: S.startedAt,
      phase: S.phase,
    }).catch(function () {});
  }

  async function fetchHintStatus(token) {
    for (let attempt = 0; attempt < 2; attempt++) {
      try {
        const status = await P.post('/minesweeper-hint.php', { token: token, action: 'status' });
        if (status && status.ok) return status;
      } catch (e) {}
      if (attempt === 0) await new Promise(function (resolve) { setTimeout(resolve, 250); });
    }
    return null;
  }

  async function restore() {
    let saved = null;
    try { saved = await P.loadGame(GAME_KEY); } catch (e) { saved = null; }
    if (!saved || !saved.board || !Array.isArray(saved.board.mine_map) || !Array.isArray(saved.board.numbers)) return false;
    if (saved.phase !== 'running' || !saved.diff || !CONFIGS[saved.diff]) return false;
    const rows = parseInt(saved.board.rows, 10), cols = parseInt(saved.board.cols, 10);
    if (!rows || !cols || saved.board.mine_map.length !== rows * cols) return false;

    S.diff = saved.diff;
    S.board = saved.board;
    S.token = saved.token || null;
    clearHintMark();
    S.hintsUsed = 0;
    S.paidHints = 0;
    S.hintMarks = 0;
    S.hintPending = false;
    if (P.isGuest || !S.token) {
      // Lokale Runden (Gast oder ohne Server-Token) speichern ihre verbrauchten
      // freien Hinweise im Spielstand. Angemeldete Konten fragen den Server.
      S.hintsUsed = Math.max(0, Math.min(FREE_HINTS, parseInt(saved.hintsUsed, 10) || 0));
    } else {
      const restoreToken = S.token;
      const status = await fetchHintStatus(restoreToken);
      if (status) applyHintMeta(status);
      else P.toast('Hinweis-Zähler konnten nicht geladen werden.', 'error');
      if (S.token !== restoreToken) return true;
    }
    S.revealed = Array.isArray(saved.revealed) ? saved.revealed.map(Number).filter(function (i) {
      return Number.isInteger(i) && i >= 0 && i < rows * cols;
    }) : [];
    S.flags = Array.isArray(saved.flags) ? saved.flags.map(Number).filter(function (i) {
      return Number.isInteger(i) && i >= 0 && i < rows * cols;
    }) : [];
    S.startedAt = parseInt(saved.startedAt, 10) || Date.now();
    S.elapsed = Math.max(0, Math.floor((Date.now() - S.startedAt) / 1000));
    S.phase = 'running';
    S.mineHit = -1;
    S.showMines = false;
    S.submitted = false;
    S.focusIndex = 0;
    clearTapTracking();
    loadBest();
    updateDiffButtons();
    buildBoard();
    startTimer();
    updateHud();
    setStatus(label() + ' · ' + cols + '×' + rows + ' · ' + S.board.mines + ' Minen'
      + (S.token ? ' · fortgesetzt' : ' · ohne Wertung'));
    if (P.hideStartGate) P.hideStartGate();
    return true;
  }

  // ---------------------------------------------------------------- Test-Hook

  if (typeof globalThis !== 'undefined' && globalThis.__MINESWEEPER_TEST__ === true) {
    globalThis.__minesweeperTest = {
      state: S,
      configs: CONFIGS,
      isTapFlag: isTapFlag,
      tapCell: tapCell,
      onCellClick: onCellClick,
      applyControls: applyControls,
      loadControls: loadControls,
      storeControls: storeControls,
      clearTapTracking: clearTapTracking,
      reveal: reveal,
      toggleFlag: toggleFlag,
      chord: chord,
      applyHintMeta: applyHintMeta,
      hintLabel: hintLabel,
      syncHintButton: syncHintButton,
      pickSafeHiddenCell: pickSafeHiddenCell,
      useHint: useHint,
    };
    return;
  }

  // ---------------------------------------------------------------- Events

  if (newBtn) newBtn.addEventListener('click', function () { startGame(S.diff); });
  if (hintBtn) hintBtn.addEventListener('click', function () { useHint(); });
  if (flagBtn) {
    flagBtn.addEventListener('click', function () {
      if (isTapFlag()) return;
      S.flagMode = !S.flagMode;
      syncFlagButton();
    });
  }
  if (controlInputs.length) {
    root.addEventListener('change', function (e) {
      const input = e.target;
      if (!input || input.name !== 'ms-control') return;
      S.controlMode = input.value === 'tap-flag' ? 'tap-flag' : 'flag-mode';
      storeControls();
      applyControls();
    });
  }
  if (diffEl) {
    diffEl.addEventListener('click', function (e) {
      const btn = e.target.closest('[data-diff]');
      if (!btn) return;
      const diff = btn.getAttribute('data-diff');
      if (diff === 'boss' && !BOSS_OWNED) return;
      if (diff) startGame(diff);
    });
  }

  // ---------------------------------------------------------------- Init

  (async function init() {
    loadControls();
    applyControls();
    loadBest();
    updateDiffButtons();
    updateHud();
    const resumed = await restore();
    if (resumed) return;
    const begin = function () { startGame(S.diff); };
    if (P.startGate) P.startGate(begin);
    else begin();
  })();
})();
