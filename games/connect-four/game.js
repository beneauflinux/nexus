/**
 * NEXUS Arcade – Vier gewinnt (gegen KI)
 * ============================================================================
 * Vanilla JS (ES2020). Nutzt die Plattform-API aus assets/js/platform.js:
 *
 *   Platform.startSession(gameKey, difficulty) → Token | null  (Rundenstart)
 *   Platform.post('/connect-four-move.php', { token, column }) (Zug)
 *   Platform.submitResult(token, {})                           (Rundenende)
 *
 * Angemeldete Spieler spielen gegen den SERVER: Brett, KI-Zug und Ergebnis
 * liegen in api/connect-four-move.php; die Punktevergabe wertet nur diesen
 * Zustand aus. Gäste spielen lokal (ungewertet).
 */
(function () {
  'use strict';

  // ------------------------------------------------------------ Konstanten

  const GAME_KEY = 'connect-four';
  const COLS = 7;
  const ROWS = 6;
  const CELLS = COLS * ROWS;
  const AI_DELAY = 380;
  const MIN_ROUND_MS = 3600; // Server verlangt mindestens 3 s Rundenzeit

  const DIFF_LABELS = { easy: 'Leicht', medium: 'Mittel', hard: 'Schwer' };
  const RESULT_TITLES = { win: 'Sieg!', draw: 'Unentschieden', loss: 'Niederlage' };

  const Platform = window.Platform || {
    isGuest: true,
    startSession: async function () { return null; },
    submitResult: async function () { return null; },
    post: async function () { return { ok: false }; },
    toast: function () {},
    confirm: async function () { return false; },
  };
  const Result = window.GameResult;

  // ------------------------------------------------------------ Spielzustand

  const S = {
    difficulty: 'medium',
    daily: false,          // Tages-Challenge (?daily=1) – ein Versuch pro Tag
    roundNumber: 0,
    roundSeq: 0,
    roundStartedAt: 0,
    board: new Array(CELLS).fill(null),
    playerSymbol: 'X',
    aiSymbol: 'O',
    turn: null,
    roundOver: false,
    stats: { win: 0, draw: 0, loss: 0 },
    serverMode: false,
    token: null,
    aiTimer: null,
  };

  let els = {};
  let cells = [];
  let dropBtns = [];

  // ------------------------------------------------------------ Brett-Helfer

  function index(row, col) { return row * COLS + col; }
  function colOf(i) { return i % COLS; }
  function randomOf(arr) { return arr[Math.floor(Math.random() * arr.length)]; }

  /** Alle 69 Viererfenster. */
  const WINDOWS = (function () {
    const out = [];
    const dirs = [[0, 1], [1, 0], [1, 1], [1, -1]];
    for (let r = 0; r < ROWS; r++) {
      for (let c = 0; c < COLS; c++) {
        dirs.forEach(function (d) {
          const er = r + 3 * d[0];
          const ec = c + 3 * d[1];
          if (er < 0 || er >= ROWS || ec < 0 || ec >= COLS) return;
          const line = [];
          for (let k = 0; k < 4; k++) line.push(index(r + k * d[0], c + k * d[1]));
          out.push(line);
        });
      }
    }
    return out;
  })();

  /** Gewinnlinie suchen: { symbol, line } | null */
  function winningLine(b) {
    for (let i = 0; i < WINDOWS.length; i++) {
      const line = WINDOWS[i];
      const first = b[line[0]];
      if (!first) continue;
      if (first === b[line[1]] && first === b[line[2]] && first === b[line[3]]) {
        return { symbol: first, line: line };
      }
    }
    return null;
  }

  function freeCols(b) {
    const out = [];
    for (let c = 0; c < COLS; c++) if (!b[index(0, c)]) out.push(c);
    return out;
  }

  function canDrop(b, col) {
    return col >= 0 && col < COLS && !b[index(0, col)];
  }

  /** Stein fallen lassen: Feldindex oder -1. */
  function drop(b, col, sym) {
    if (!canDrop(b, col)) return -1;
    for (let r = ROWS - 1; r >= 0; r--) {
      const i = index(r, col);
      if (!b[i]) { b[i] = sym; return i; }
    }
    return -1;
  }

  function boardFromString(str) {
    const out = [];
    const s = String(str || '');
    for (let i = 0; i < CELLS; i++) {
      const ch = s.charAt(i);
      out.push(ch === '' || ch === '.' ? null : ch);
    }
    return out;
  }

  // ------------------------------------------------------------ Lokale KI (nur Gast)

  function completingCol(b, sym) {
    const cols = freeCols(b);
    for (let k = 0; k < cols.length; k++) {
      const test = b.slice();
      drop(test, cols[k], sym);
      const win = winningLine(test);
      if (win && win.symbol === sym) return cols[k];
    }
    return -1;
  }

  function localAiCol() {
    const free = freeCols(S.board);
    if (!free.length) return -1;

    if (S.difficulty === 'easy') {
      if (Math.random() < 0.25) return randomOf(free);
      const w = completingCol(S.board, S.aiSymbol);
      if (w >= 0) return w;
      if (Math.random() < 0.5) {
        const bl = completingCol(S.board, S.playerSymbol);
        if (bl >= 0) return bl;
      }
      return randomOf(free);
    }

    const win = completingCol(S.board, S.aiSymbol);
    if (win >= 0) return win;
    const block = completingCol(S.board, S.playerSymbol);
    if (block >= 0) return block;

    // Gast-KI ohne tiefe Suche: Mitte zuerst, sonst linke freie Spalte.
    const order = [3, 2, 4, 1, 5, 0, 6];
    for (let i = 0; i < order.length; i++) {
      if (free.indexOf(order[i]) !== -1) return order[i];
    }
    return free[0];
  }

  // ------------------------------------------------------------ Server-Anbindung

  function request(payload) {
    if (typeof Platform.post !== 'function') return Promise.resolve({ ok: false });
    return Platform.post('/connect-four-move.php', payload).catch(function () { return { ok: false }; });
  }

  async function startServerRound(myRound) {
    S.serverMode = true;
    S.turn = null;
    lockBoard(true);
    setStatus('Runde wird vorbereitet…', '');
    els.hudTurn.textContent = '–';

    let token = null;
    try {
      token = await Platform.startSession(GAME_KEY, S.difficulty, S.daily ? { daily: true } : null);
    } catch (e) { token = null; }
    if (myRound !== S.roundSeq) return;

    if (!token) {
      // Bei der Tages-Challenge niemals auf eine lokale (ungewertete) Runde ausweichen.
      // Der Server sagt genau, warum (z. B. Versuch bereits gewertet) – das anzeigen.
      if (S.daily) {
        showDailyNotice(Platform.lastSessionError || 'Die Tages-Challenge konnte nicht gestartet werden.');
        return;
      }
      startLocalRound(myRound);
      return;
    }
    S.token = token;

    const res = await request({ token: token, column: -1 });
    if (myRound !== S.roundSeq) return;

    if (!res || !res.ok) {
      S.token = null;
      if (S.daily) { showDailyNotice((res && res.error) || 'Die Tages-Challenge ist heute bereits gespielt.'); return; }
      Platform.toast((res && res.error) || 'Runde konnte nicht geladen werden.', 'error');
      startLocalRound(myRound);
      return;
    }
    applyServerState(res, myRound);
  }

  function applyServerState(res, myRound) {
    const prev = S.board.slice();
    S.playerSymbol = res.player_symbol || 'X';
    S.aiSymbol = res.ai_symbol || 'O';
    S.board = boardFromString(res.board);
    renderLegend();
    renderBoard(prev, Number.isInteger(res.last) ? res.last : -1);

    if (res.status === 'finished') {
      showServerResult(res, myRound);
      return;
    }

    S.roundOver = false;
    S.turn = res.turn === 'ai' ? 'ai' : 'player';
    lockBoard(S.turn !== 'player');
    renderTurn();
  }

  async function serverMove(col) {
    if (!S.token) return;
    const myRound = S.roundSeq;

    const idx = drop(S.board, col, S.playerSymbol);
    if (idx < 0) return;
    renderStone(idx, S.playerSymbol);
    S.turn = 'ai';
    lockBoard(true);
    renderTurn();

    const res = await request({ token: S.token, column: col });
    if (myRound !== S.roundSeq) return;

    if (!res || !res.ok) {
      Platform.toast((res && res.error) || 'Zug konnte nicht gesendet werden.', 'error');
      const fresh = await request({ token: S.token, column: -1 });
      if (myRound !== S.roundSeq) return;
      if (fresh && fresh.ok) applyServerState(fresh, myRound);
      return;
    }
    applyServerState(res, myRound);
  }

  function showServerResult(res, myRound) {
    if (S.roundOver) return;
    S.roundOver = true;
    S.turn = null;
    lockBoard(true);
    renderTurn();

    const outcome = res.winner === 'draw'
      ? 'draw'
      : (res.winner === S.playerSymbol ? 'win' : 'loss');

    markWinLine(Array.isArray(res.line) ? res.line : null, outcome);
    S.stats[outcome]++;
    renderStats();
    const quickStarted = !!(Result && Result.quickNext && Result.quickNext({
      gameKey: GAME_KEY,
      daily: S.daily,
      tone: outcome === 'win' ? 'win' : (outcome === 'draw' ? 'draw' : 'loss'),
      title: RESULT_TITLES[outcome] || 'Runde beendet',
      quickStartDelay: 600,
      quickStartReducedDelay: 120,
      action: beginRound,
    }));

    const token = S.token;
    S.token = null;
    if (token) submitVerifiedRound(token, myRound, outcome, quickStarted);
    else if (!quickStarted) showConnectResult(outcome, null, Platform.isGuest
      ? Result.guestNote()
      : 'Diese Runde lief ohne Serverprüfung – keine Punkte.');
  }

  async function submitVerifiedRound(token, myRound, outcome, quickStarted) {
    const elapsed = Date.now() - S.roundStartedAt;
    if (elapsed < MIN_ROUND_MS) {
      await new Promise(function (resolve) { setTimeout(resolve, MIN_ROUND_MS - elapsed); });
    }

    // Die Wertung läuft auch nach dem Schnellstart weiter; nur der Hub entfällt.
    let awarded = null;
    try { awarded = await Platform.submitResult(token, {}); } catch (e) { awarded = null; }
    if (quickStarted) {
      if (!awarded) Platform.toast('Die Wertung konnte nicht gespeichert werden.', 'error');
      return;
    }
    if (myRound !== S.roundSeq) return;

    showConnectResult(outcome, awarded, awarded ? '' : 'Die Wertung konnte nicht gespeichert werden.');
  }

  // ------------------------------------------------------------ DOM & Rendering

  function init() {
    const root = document.querySelector('.gp-connectfour');
    if (!root) return;

    els = {
      hudDiff: root.querySelector('#cf-hud-diff'),
      hudRound: root.querySelector('#cf-hud-round'),
      hudTurn: root.querySelector('#cf-hud-turn'),
      diffWrap: root.querySelector('#cf-diff-wrap'),
      diffGroup: root.querySelector('#cf-diff-group'),
      status: root.querySelector('#cf-status'),
      dailyBanner: root.querySelector('#cf-daily-banner'),
      board: root.querySelector('#cf-board'),
      dropbar: root.querySelector('#cf-dropbar'),
      legend: root.querySelector('#cf-legend'),
      restart: root.querySelector('#cf-restart'),
      statWin: root.querySelector('#cf-stat-win'),
      statDraw: root.querySelector('#cf-stat-draw'),
      statLoss: root.querySelector('#cf-stat-loss'),
      statHint: root.querySelector('#cf-stat-hint'),
    };

    cells = Array.prototype.slice.call(els.board.querySelectorAll('.cf-cell'));
    dropBtns = Array.prototype.slice.call(els.dropbar.querySelectorAll('.cf-drop'));
    if (!els.board || cells.length !== CELLS) return;

    bindEvents();

    // Tages-Challenge: Stufe kommt vom Server, ein Versuch pro Tag.
    S.daily = !Platform.isGuest && new URLSearchParams(window.location.search).get('daily') === '1';
    if (S.daily) {
      if (els.dailyBanner) els.dailyBanner.hidden = false;
      els.hudDiff.textContent = 'Tages-Challenge';
      els.diffGroup.querySelectorAll('.diff-btn').forEach(function (b) { b.disabled = true; });
    } else {
      // Direktlink aus der Rangliste (?difficulty=hard) übernimmt die Stufe.
      if (Platform.difficultyFromUrl) {
        S.difficulty = Platform.difficultyFromUrl(['easy', 'medium', 'hard'], S.difficulty);
      }
      els.hudDiff.textContent = DIFF_LABELS[S.difficulty];
    }
    renderStats();
    if (Platform.startGate) Platform.startGate(beginRound, { daily: S.daily, defer: Platform.directMatch });
    else beginRound();
  }

  function bindEvents() {
    // Startet die KI-Runde erst, wenn der Computer-Modus sichtbar ist
    // (bei Direktlink auf eine 1v1-Partie läuft sonst eine leere Session mit).
    const tabAi = document.getElementById('cf-tab-ai');
    if (tabAi) {
      tabAi.addEventListener('click', function () {
        if (S.pendingStart) {
          S.pendingStart = false;
          beginRound();
        }
      });
    }

    els.board.addEventListener('click', function (e) {
      const cell = e.target.closest('.cf-cell');
      if (!cell) return;
      onColumn(colOf(Number(cell.dataset.index)));
    });

    els.board.addEventListener('mouseover', function (e) {
      const cell = e.target.closest('.cf-cell');
      if (!cell) return;
      highlightColumn(Number(cell.dataset.col));
    });
    els.board.addEventListener('mouseleave', function () { highlightColumn(-1); });

    els.dropbar.addEventListener('click', function (e) {
      const btn = e.target.closest('.cf-drop');
      if (!btn) return;
      onColumn(Number(btn.dataset.col));
    });
    els.dropbar.addEventListener('mouseover', function (e) {
      const btn = e.target.closest('.cf-drop');
      if (btn) highlightColumn(Number(btn.dataset.col));
    });
    els.dropbar.addEventListener('mouseleave', function () { highlightColumn(-1); });

    els.diffGroup.addEventListener('click', function (e) {
      const btn = e.target.closest('.diff-btn');
      if (btn) setDifficulty(btn.dataset.diff);
    });

    els.restart.addEventListener('click', beginRound);
  }

  function highlightColumn(col) {
    cells.forEach(function (cell) {
      cell.classList.toggle('is-hover-col', col >= 0 && Number(cell.dataset.col) === col);
    });
    dropBtns.forEach(function (btn) {
      btn.classList.toggle('is-hover-col', col >= 0 && Number(btn.dataset.col) === col);
    });
  }

  function renderStone(idx, sym) {
    const cell = cells[idx];
    if (!cell) return;
    const old = cell.querySelector('.cf-stone');
    if (old) old.remove();
    const stone = document.createElement('span');
    stone.className = 'cf-stone ' + (sym === 'X' ? 'cf-x' : 'cf-o');
    cell.appendChild(stone);
    cell.classList.add('filled');
    cell.setAttribute('aria-label', 'Spalte ' + (colOf(idx) + 1) + ', Reihe ' + (Math.floor(idx / COLS) + 1) + ' – ' + sym);
  }

  /** Brett aus S.board neu zeichnen; `last` bekommt die Einwurf-Markierung. */
  function renderBoard(prev, last) {
    cells.forEach(function (cell, i) {
      const sym = S.board[i];
      const existing = cell.querySelector('.cf-stone');
      cell.classList.remove('cf-win', 'cf-last');
      if (!sym) {
        if (existing) existing.remove();
        cell.classList.remove('filled');
        cell.setAttribute('aria-label', 'Spalte ' + (colOf(i) + 1) + ', Reihe ' + (Math.floor(i / COLS) + 1) + ' – leer');
        return;
      }
      if (!existing || (prev[i] !== sym)) {
        renderStone(i, sym);
      }
    });
    if (last >= 0 && last < CELLS) cells[last].classList.add('cf-last');
  }

  function markWinLine(line, outcome) {
    if (!Array.isArray(line)) return;
    const cls = outcome === 'win' ? 'is-player' : 'is-ai';
    line.forEach(function (i) {
      cells[i].classList.add('cf-win');
      cells[i].classList.add(cls);
    });
  }

  function clearCells() {
    cells.forEach(function (cell, i) {
      cell.className = 'cf-cell';
      cell.innerHTML = '';
      cell.setAttribute('aria-label', 'Spalte ' + (colOf(i) + 1) + ', Reihe ' + (Math.floor(i / COLS) + 1) + ' – leer');
    });
    els.board.classList.remove('cf-has-winner', 'cf-draw', 'cf-locked');
    highlightColumn(-1);
  }

  function lockBoard(locked) {
    els.board.classList.toggle('cf-locked', locked);
    dropBtns.forEach(function (btn) { btn.disabled = locked; });
  }

  function setStatus(text, cls) {
    els.status.className = 'cf-status' + (cls ? ' ' + cls : '');
    els.status.textContent = text;
  }

  function renderTurn() {
    if (S.roundOver) {
      setStatus('Runde beendet', 'is-done');
      els.hudTurn.textContent = '–';
      return;
    }
    if (S.turn === 'player') {
      setStatus('', 'is-player');
      els.status.innerHTML = 'Du bist am Zug <span class="cf-sym">(' + S.playerSymbol + ')</span>';
      els.hudTurn.textContent = 'Du';
    } else if (S.turn === 'ai') {
      setStatus('', 'is-ai');
      els.status.innerHTML = 'KI denkt<span class="cf-dots" aria-hidden="true"><i></i><i></i><i></i></span>';
      els.hudTurn.textContent = 'KI';
    } else {
      setStatus('Runde wird vorbereitet…', '');
      els.hudTurn.textContent = '–';
    }
  }

  function renderStats() {
    els.statWin.textContent = String(S.stats.win);
    els.statDraw.textContent = String(S.stats.draw);
    els.statLoss.textContent = String(S.stats.loss);
    const played = S.stats.win + S.stats.draw + S.stats.loss;
    els.statHint.textContent = played === 0
      ? 'Noch keine Runden gespielt.'
      : played + (played === 1 ? ' Runde' : ' Runden') + ' gespielt.';
  }

  function renderLegend() {
    els.legend.innerHTML = 'Du: <b class="you">' + S.playerSymbol + '</b> · KI: <b class="ki">' + S.aiSymbol + '</b>';
  }

  function showConnectResult(outcome, awarded, note) {
    const actions = [];
    if (!S.daily) {
      actions.push({ label: 'Nächste Runde', variant: 'primary', onClick: beginRound });
      actions.push({ label: 'Schwierigkeit wählen', onClick: focusDifficultyPicker });
    }

    Result.show({
      gameKey: GAME_KEY,
      difficulty: S.difficulty,
      daily: S.daily,
      dailyRank: true,
      tone: outcome === 'win' ? 'win' : (outcome === 'draw' ? 'draw' : 'loss'),
      title: (S.daily ? 'Tages-Challenge: ' : '') + (RESULT_TITLES[outcome] || 'Runde beendet'),
      subtitle: S.daily ? 'Ein Versuch pro Tag.' : 'Gegen den Computer.',
      stats: [
        { label: 'Modus', value: S.daily ? 'Tages-Challenge' : 'Gegen Computer' },
        { label: 'Stufe', value: DIFF_LABELS[S.difficulty] || 'Mittel' },
      ],
      rewardHtml: Result.rewardHtml(awarded),
      note: note,
      quickStart: !S.daily && (Platform.isGuest || !!awarded),
      quickStartDelay: 600,
      quickStartReducedDelay: 120,
      actions: actions,
    });
  }

  /** Hinweis, wenn die Tages-Challenge heute nicht (mehr) spielbar ist. */
  function showDailyNotice(message) {
    S.roundOver = true;
    S.turn = null;
    lockBoard(true);
    setStatus('Tages-Challenge', 'is-done');
    Result.show({
      gameKey: GAME_KEY,
      difficulty: S.difficulty,
      daily: true,
      tone: 'neutral',
      kicker: 'Tages-Challenge',
      title: 'Tages-Challenge',
      subtitle: 'Ein Versuch pro Tag.',
      note: message || 'Heute bereits gespielt.',
      actions: [{ label: 'Normale Runde', href: Platform.url('games/connect-four/') }],
    });
  }

  function focusDifficultyPicker() {
    const reduced = !!(Platform.reduceMotion && Platform.reduceMotion(GAME_KEY));
    els.diffGroup.scrollIntoView({ behavior: reduced ? 'auto' : 'smooth', block: 'center' });
    const active = els.diffGroup.querySelector('.diff-btn.active') || els.diffGroup.querySelector('.diff-btn');
    if (active) active.focus({ preventScroll: true });
  }

  // ------------------------------------------------------------ Rundenablauf

  function setDifficulty(diff) {
    if (S.daily) return; // Stufe ist bei der Tages-Challenge vorgegeben
    if (!DIFF_LABELS[diff] || diff === S.difficulty) return;
    S.difficulty = diff;
    els.hudDiff.textContent = DIFF_LABELS[diff];
    els.diffGroup.querySelectorAll('.diff-btn').forEach(function (b) {
      b.classList.toggle('active', b.dataset.diff === diff);
    });
    beginRound();
  }

  function beginRound() {
    const aiView = document.getElementById('cf-mode-ai');
    if (aiView && aiView.hidden) {
      S.pendingStart = true;
      return;
    }

    if (Platform.hideStartGate) Platform.hideStartGate();
    S.roundSeq++;
    S.roundStartedAt = Date.now();
    const myRound = S.roundSeq;
    S.roundNumber++;
    clearTimeout(S.aiTimer);

    S.board = new Array(CELLS).fill(null);
    S.roundOver = false;
    S.turn = null;
    S.token = null;

    clearCells();
    Result.hide();
    els.hudRound.textContent = String(S.roundNumber);

    if (Platform.isGuest) startLocalRound(myRound);
    else startServerRound(myRound);
  }

  /** Gäste / Fallback: Runde komplett im Browser (ungewertet). */
  function startLocalRound(myRound) {
    S.serverMode = false;
    S.playerSymbol = 'X';
    S.aiSymbol = 'O';
    S.turn = 'player';
    S.roundOver = false;
    renderLegend();
    lockBoard(false);
    renderTurn();
    if (myRound !== S.roundSeq) return;
  }

  function onColumn(col) {
    if (S.roundOver || S.turn !== 'player') return;
    if (!canDrop(S.board, col)) {
      Platform.toast('Diese Spalte ist voll.', 'error');
      return;
    }
    if (S.serverMode) {
      if (S.token) serverMove(col);
      return;
    }
    localPlayerMove(col);
  }

  function localPlayerMove(col) {
    const idx = drop(S.board, col, S.playerSymbol);
    if (idx < 0) return;
    renderStone(idx, S.playerSymbol);
    cells[idx].classList.add('cf-last');

    const win = winningLine(S.board);
    if (win) return finishLocal(win);

    S.turn = 'ai';
    lockBoard(true);
    renderTurn();

    const myRound = S.roundSeq;
    S.aiTimer = setTimeout(function () {
      if (myRound !== S.roundSeq) return;
      const aiCol = localAiCol();
      const aiIdx = drop(S.board, aiCol, S.aiSymbol);
      if (aiIdx >= 0) {
        cells.forEach(function (c) { c.classList.remove('cf-last'); });
        renderStone(aiIdx, S.aiSymbol);
        cells[aiIdx].classList.add('cf-last');
      }
      const aiWin = winningLine(S.board);
      if (aiWin) return finishLocal(aiWin);

      if (!freeCols(S.board).length) return finishLocal({ symbol: 'draw', line: null });

      S.turn = 'player';
      lockBoard(false);
      renderTurn();
    }, Platform.motionMs ? Platform.motionMs(GAME_KEY, AI_DELAY, 80) : AI_DELAY);
  }

  function finishLocal(win) {
    S.roundOver = true;
    S.turn = null;
    lockBoard(true);

    const outcome = win.symbol === 'draw'
      ? 'draw'
      : (win.symbol === S.playerSymbol ? 'win' : 'loss');

    if (win.line) {
      const cls = outcome === 'win' ? 'is-player' : 'is-ai';
      win.line.forEach(function (i) { cells[i].classList.add('cf-win', cls); });
    } else {
      els.board.classList.add('cf-draw');
    }

    S.stats[outcome]++;
    renderStats();
    renderTurn();
    showConnectResult(outcome, null, Platform.isGuest
      ? Result.guestNote()
      : 'Diese Runde lief ohne Serverprüfung – keine Punkte.');
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
