/**
 * NEXUS Arcade – Reversi (gegen KI)
 * ============================================================================
 * Vanilla JS (ES2020). Nutzt die Plattform-API aus assets/js/platform.js:
 *
 *   Platform.startSession(gameKey, difficulty) → Token | null  (Rundenstart)
 *   Platform.post('/reversi-move.php', { token, cell })        (Zug)
 *   Platform.submitResult(token, {})                           (Rundenende)
 *
 * Angemeldete Spieler spielen gegen den SERVER: Brett, KI-Zug und Ergebnis
 * liegen in api/reversi-move.php; die Punktevergabe wertet nur diesen
 * Zustand aus. Gäste spielen lokal (ungewertet).
 */
(function () {
  'use strict';

  // ------------------------------------------------------------ Konstanten

  const GAME_KEY = 'reversi';
  const SIZE = 8;
  const CELLS = SIZE * SIZE;
  const AI_DELAY = 220;
  const MIN_ROUND_MS = 5200; // Server verlangt mindestens 5 s Rundenzeit

  const DIFF_LABELS = { easy: 'Leicht', medium: 'Mittel', hard: 'Schwer' };
  const RESULT_TITLES = { win: 'Sieg!', draw: 'Unentschieden', loss: 'Niederlage' };

  // Stellungsgewichte wie in der Server-KI (Ecken stark, Felder daneben schwach).
  const WEIGHTS = [
    120, -20, 20, 5, 5, 20, -20, 120,
    -20, -40, -5, -5, -5, -5, -40, -20,
    20, -5, 15, 3, 3, 15, -5, 20,
    5, -5, 3, 3, 3, 3, -5, 5,
    5, -5, 3, 3, 3, 3, -5, 5,
    20, -5, 15, 3, 3, 15, -5, 20,
    -20, -40, -5, -5, -5, -5, -40, -20,
    120, -20, 20, 5, 5, 20, -20, 120
  ];

  const DIRS = [[-1, -1], [-1, 0], [-1, 1], [0, -1], [0, 1], [1, -1], [1, 0], [1, 1]];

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
    roundNumber: 0,
    roundSeq: 0,
    roundStartedAt: 0,
    board: new Array(CELLS).fill(null),
    playerSymbol: 'X',
    aiSymbol: 'O',
    turn: null,
    legal: [],
    pass: null,
    roundOver: false,
    serverMode: false,
    token: null,
    aiTimer: null,
    stats: { win: 0, draw: 0, loss: 0 },
  };

  let els = {};
  let cells = [];

  // ------------------------------------------------------------ Regel-Helfer

  function index(row, col) { return row * SIZE + col; }
  function rowOf(i) { return Math.floor(i / SIZE); }
  function colOf(i) { return i % SIZE; }
  function otherSym(sym) { return sym === 'X' ? 'O' : 'X'; }
  function randomOf(arr) { return arr[Math.floor(Math.random() * arr.length)]; }

  /** Startstellung: X beginnt, je zwei Steine in der Mitte. */
  function initialBoard() {
    const b = new Array(CELLS).fill(null);
    b[index(3, 3)] = 'O';
    b[index(3, 4)] = 'X';
    b[index(4, 3)] = 'X';
    b[index(4, 4)] = 'O';
    return b;
  }

  /** Felder, die ein Zug auf idx umdreht (leer = Zug nicht erlaubt). */
  function flipsFor(board, idx, sym) {
    if (idx < 0 || idx >= CELLS || board[idx]) return [];
    const opp = otherSym(sym);
    const row = rowOf(idx);
    const col = colOf(idx);
    const out = [];

    for (let d = 0; d < DIRS.length; d++) {
      const dr = DIRS[d][0];
      const dc = DIRS[d][1];
      let r = row + dr;
      let c = col + dc;
      const line = [];

      while (r >= 0 && r < SIZE && c >= 0 && c < SIZE) {
        const cell = board[index(r, c)];
        if (cell === opp) {
          line.push(index(r, c));
          r += dr;
          c += dc;
          continue;
        }
        if (cell === sym && line.length) {
          for (let k = 0; k < line.length; k++) out.push(line[k]);
        }
        break;
      }
    }
    return out;
  }

  /** Zug ausführen; gibt die gedrehten Felder zurück. */
  function applyMove(board, idx, sym) {
    const flips = flipsFor(board, idx, sym);
    if (!flips.length) return [];
    board[idx] = sym;
    for (let i = 0; i < flips.length; i++) board[flips[i]] = sym;
    return flips;
  }

  function legalMoves(board, sym) {
    const out = [];
    for (let i = 0; i < CELLS; i++) {
      if (!board[i] && flipsFor(board, i, sym).length) out.push(i);
    }
    return out;
  }

  function counts(board) {
    let x = 0;
    let o = 0;
    for (let i = 0; i < CELLS; i++) {
      if (board[i] === 'X') x++;
      else if (board[i] === 'O') o++;
    }
    return { X: x, O: o };
  }

  function winnerOf(board) {
    const c = counts(board);
    if (c.X === c.O) return 'draw';
    return c.X > c.O ? 'X' : 'O';
  }

  function boardFromString(str) {
    const s = String(str || '');
    const out = [];
    for (let i = 0; i < CELLS; i++) {
      const ch = s.charAt(i);
      out.push(ch === '' || ch === '.' ? null : ch);
    }
    return out;
  }

  // ------------------------------------------------------------ Lokale KI (Gast)

  function localAiMove() {
    const moves = legalMoves(S.board, S.aiSymbol);
    if (!moves.length) return -1;

    if (S.difficulty === 'easy' && Math.random() < 0.7) return randomOf(moves);
    if (S.difficulty === 'medium' && Math.random() < 0.25) return randomOf(moves);
    return greedyMove(moves);
  }

  function greedyMove(moves) {
    let best = moves[0];
    let bestScore = -Infinity;

    for (let m = 0; m < moves.length; m++) {
      const idx = moves[m];
      const b = S.board.slice();
      const flips = applyMove(b, idx, S.aiSymbol);
      let score = WEIGHTS[idx] + flips.length * 2;
      score += (legalMoves(b, S.aiSymbol).length - legalMoves(b, S.playerSymbol).length) * 3;
      if (score > bestScore) {
        bestScore = score;
        best = idx;
      }
    }
    return best;
  }

  // ------------------------------------------------------------ Server-Anbindung

  function request(payload) {
    if (typeof Platform.post !== 'function') return Promise.resolve({ ok: false });
    return Platform.post('/reversi-move.php', payload).catch(function () { return { ok: false }; });
  }

  async function startServerRound(myRound) {
    S.serverMode = true;
    S.turn = null;
    lockBoard(true);
    setStatus('Runde wird vorbereitet…', '');
    els.hudTurn.textContent = '–';

    let token = null;
    try {
      token = await Platform.startSession(GAME_KEY, S.difficulty, null);
    } catch (e) { token = null; }
    if (myRound !== S.roundSeq) return;

    if (!token) {
      Platform.toast(Platform.lastSessionError || 'Runde konnte nicht gestartet werden.', 'error');
      startLocalRound(myRound);
      return;
    }
    S.token = token;

    const res = await request({ token: token, cell: -1 });
    if (myRound !== S.roundSeq) return;

    if (!res || !res.ok) {
      S.token = null;
      Platform.toast((res && res.error) || 'Runde konnte nicht geladen werden.', 'error');
      startLocalRound(myRound);
      return;
    }
    applyServerState(res, myRound);
  }

  function applyServerState(res, myRound) {
    S.playerSymbol = res.player_symbol || 'X';
    S.aiSymbol = res.ai_symbol || 'O';
    S.board = boardFromString(res.board);
    S.legal = Array.isArray(res.legal) ? res.legal : [];
    S.pass = res.pass || null;

    renderBoard(Array.isArray(res.flips) ? res.flips : [], Number.isInteger(res.last) ? res.last : -1);

    if (res.status === 'finished') {
      showServerResult(res, myRound);
      return;
    }

    S.roundOver = false;
    S.turn = res.turn === 'ai' ? 'ai' : 'player';
    lockBoard(S.turn !== 'player');
    renderLegal();
    renderTurn();
  }

  async function serverMove(idx) {
    if (!S.token) return;
    const myRound = S.roundSeq;

    const flips = applyMove(S.board, idx, S.playerSymbol);
    if (!flips.length) return;

    // Sofort zeichnen, damit der Zug nicht auf die Antwort wartet.
    S.legal = [];
    renderBoard([idx].concat(flips), idx);
    lockBoard(true);
    S.turn = 'ai';
    renderTurn();

    const res = await request({ token: S.token, cell: idx });
    if (myRound !== S.roundSeq) return;

    if (!res || !res.ok) {
      Platform.toast((res && res.error) || 'Zug konnte nicht gesendet werden.', 'error');
      const fresh = await request({ token: S.token, cell: -1 });
      if (myRound === S.roundSeq && fresh && fresh.ok) applyServerState(fresh, myRound);
      return;
    }
    applyServerState(res, myRound);
  }

  function showServerResult(res, myRound) {
    const outcome = res.winner === 'draw'
      ? 'draw'
      : (res.winner === S.playerSymbol ? 'win' : 'loss');
    endRound(outcome);

    const quickStarted = !!(Result && Result.quickNext && Result.quickNext({
      gameKey: GAME_KEY,
      tone: outcome === 'win' ? 'win' : (outcome === 'draw' ? 'draw' : 'loss'),
      title: RESULT_TITLES[outcome] || 'Runde beendet',
      quickStartDelay: 600,
      quickStartReducedDelay: 120,
      action: beginRound,
    }));

    const token = S.token;
    S.token = null;
    if (token) submitVerifiedRound(token, myRound, outcome, quickStarted);
    else if (!quickStarted) showReversiResult(outcome, null, Platform.isGuest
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

    showReversiResult(outcome, awarded, awarded ? '' : 'Die Wertung konnte nicht gespeichert werden.');
  }

  // ------------------------------------------------------------ DOM & Rendering

  function init() {
    const root = document.querySelector('.gp-reversi');
    if (!root) return;

    // Direktlink aus der Rangliste (?difficulty=hard) übernimmt die Stufe.
    if (Platform.difficultyFromUrl) {
      S.difficulty = Platform.difficultyFromUrl(['easy', 'medium', 'hard'], S.difficulty);
    }

    els = {
      hudDiff: root.querySelector('#rv-hud-diff'),
      hudRound: root.querySelector('#rv-hud-round'),
      hudTurn: root.querySelector('#rv-hud-turn'),
      diffGroup: root.querySelector('#rv-diff-group'),
      status: root.querySelector('#rv-status'),
      board: root.querySelector('#rv-board'),
      countYou: root.querySelector('#rv-count-you'),
      countAi: root.querySelector('#rv-count-ai'),
      symYou: root.querySelector('#rv-sym-you'),
      symAi: root.querySelector('#rv-sym-ai'),
      restart: root.querySelector('#rv-restart'),
      statWin: root.querySelector('#rv-stat-win'),
      statDraw: root.querySelector('#rv-stat-draw'),
      statLoss: root.querySelector('#rv-stat-loss'),
      statHint: root.querySelector('#rv-stat-hint'),
    };

    cells = Array.prototype.slice.call(els.board.querySelectorAll('.rv-cell'));
    if (!els.board || cells.length !== CELLS) return;

    bindEvents();
    els.hudDiff.textContent = DIFF_LABELS[S.difficulty];
    els.symYou.textContent = S.playerSymbol;
    els.symAi.textContent = S.aiSymbol;
    renderStats();
    if (Platform.startGate) Platform.startGate(beginRound, { defer: Platform.directMatch });
    else beginRound();
  }

  function bindEvents() {
    els.board.addEventListener('click', function (e) {
      const cell = e.target.closest('.rv-cell');
      if (cell) onCell(Number(cell.dataset.index));
    });

    els.diffGroup.addEventListener('click', function (e) {
      const btn = e.target.closest('.diff-btn');
      if (btn) setDifficulty(btn.dataset.diff);
    });

    els.restart.addEventListener('click', beginRound);
  }

  /** Einzelnes Feld aus S.board neu zeichnen. */
  function renderCell(idx) {
    const cell = cells[idx];
    if (!cell) return;
    const sym = S.board[idx];
    const existing = cell.querySelector('.rv-stone');

    if (!sym) {
      if (existing) existing.remove();
      cell.classList.remove('filled');
      return;
    }
    if (existing && existing.classList.contains(sym === 'X' ? 'rv-x' : 'rv-o')) return;

    if (existing) existing.remove();
    const stone = document.createElement('span');
    stone.className = 'rv-stone ' + (sym === 'X' ? 'rv-x' : 'rv-o');
    cell.appendChild(stone);
    cell.classList.add('filled');
  }

  /** Gesamtes Brett zeichnen; `flips` werden kurz animiert. */
  function renderBoard(flips, last) {
    const flipped = Array.isArray(flips) ? flips : [];

    for (let i = 0; i < CELLS; i++) {
      const cell = cells[i];
      cell.classList.remove('rv-last', 'rv-flipped', 'rv-turned');
      renderCell(i);
      if (i === last) cell.classList.add('rv-last');
      if (flipped.indexOf(i) !== -1) {
        void cell.offsetWidth; // Animation neu starten
        cell.classList.add('rv-flipped');
        // Der gesetzte Stein ist schon über rv-last markiert; nur die gedrehten hervorheben.
        if (i !== last) cell.classList.add('rv-turned');
      }
      cell.dataset.symbol = S.board[i] || '';
    }
    renderCounts();
    renderLegal();
  }

  /** Grüne Punkte auf den erlaubten Feldern anzeigen. */
  function renderLegal() {
    const legal = (!S.roundOver && S.turn === 'player') ? S.legal : [];

    for (let i = 0; i < CELLS; i++) {
      const cell = cells[i];
      const isLegal = legal.indexOf(i) !== -1;
      cell.classList.toggle('rv-legal', isLegal);
      cell.setAttribute('aria-label', labelFor(i, isLegal));
    }
  }

  function labelFor(idx, isLegal) {
    const base = 'Reihe ' + (rowOf(idx) + 1) + ', Spalte ' + (colOf(idx) + 1);
    if (isLegal) return base + ' – Zug möglich';
    const sym = S.board[idx];
    return base + ' – ' + (sym ? (sym === 'X' ? 'schwarz' : 'weiß') : 'leer');
  }

  function renderCounts() {
    const c = counts(S.board);
    els.countYou.textContent = String(c[S.playerSymbol] ?? 0);
    els.countAi.textContent = String(c[S.aiSymbol] ?? 0);
  }

  function lockBoard(locked) {
    els.board.classList.toggle('rv-locked', locked);
  }

  function setStatus(text, cls) {
    els.status.className = 'rv-status' + (cls ? ' ' + cls : '');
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
      els.status.innerHTML = 'Du bist am Zug <span class="rv-sym">(' + S.playerSymbol + ')</span>'
        + (S.pass === S.aiSymbol ? ' – die KI musste aussetzen' : '');
      els.hudTurn.textContent = 'Du';
    } else if (S.turn === 'ai') {
      setStatus('', 'is-ai');
      els.status.innerHTML = 'KI denkt<span class="rv-dots" aria-hidden="true"><i></i><i></i><i></i></span>';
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

  /** Runde mit Ergebnis schließen – für Server- und Gastpartie gleich. */
  function endRound(outcome) {
    S.roundOver = true;
    S.turn = null;
    S.legal = [];
    S.stats[outcome]++;
    lockBoard(true);
    renderLegal();
    renderStats();
    renderTurn();

  }

  function showReversiResult(outcome, awarded, note) {
    Result.show({
      gameKey: GAME_KEY,
      difficulty: S.difficulty,
      tone: outcome === 'win' ? 'win' : (outcome === 'draw' ? 'draw' : 'loss'),
      title: RESULT_TITLES[outcome] || 'Runde beendet',
      subtitle: 'Gegen den Computer.',
      stats: [
        { label: 'Modus', value: 'Gegen Computer' },
        { label: 'Stufe', value: DIFF_LABELS[S.difficulty] || 'Mittel' },
      ],
      rewardHtml: Result.rewardHtml(awarded),
      note: note,
      quickStart: Platform.isGuest || !!awarded,
      quickStartDelay: 600,
      quickStartReducedDelay: 120,
      actions: [
        { label: 'Nächste Runde', variant: 'primary', onClick: beginRound },
        {
          label: 'Schwierigkeit wählen',
          onClick: function () {
            const reduced = !!(Platform.reduceMotion && Platform.reduceMotion(GAME_KEY));
            els.diffGroup.scrollIntoView({ behavior: reduced ? 'auto' : 'smooth', block: 'center' });
            const active = els.diffGroup.querySelector('.diff-btn.active') || els.diffGroup.querySelector('.diff-btn');
            if (active) active.focus({ preventScroll: true });
          },
        },
      ],
    });
  }

  // ------------------------------------------------------------ Rundenablauf

  function setDifficulty(diff) {
    if (!DIFF_LABELS[diff] || diff === S.difficulty) return;
    S.difficulty = diff;
    els.hudDiff.textContent = DIFF_LABELS[diff];
    els.diffGroup.querySelectorAll('.diff-btn').forEach(function (b) {
      b.classList.toggle('active', b.dataset.diff === diff);
    });
    beginRound();
  }

  function clearBoard() {
    cells.forEach(function (cell, i) {
      cell.className = 'rv-cell';
      cell.innerHTML = '';
      cell.dataset.symbol = '';
      cell.setAttribute('aria-label', labelFor(i, false));
    });
    els.board.classList.remove('rv-locked');
  }

  function beginRound() {
    if (Platform.hideStartGate) Platform.hideStartGate();
    S.roundSeq++;
    S.roundStartedAt = Date.now();
    const myRound = S.roundSeq;
    S.roundNumber++;
    clearTimeout(S.aiTimer);

    S.board = new Array(CELLS).fill(null);
    S.legal = [];
    S.pass = null;
    S.roundOver = false;
    S.turn = null;
    S.token = null;

    clearBoard();
    Result.hide();
    els.hudRound.textContent = String(S.roundNumber);

    if (Platform.isGuest) startLocalRound(myRound);
    else startServerRound(myRound);
  }

  /** Gäste: Runde komplett im Browser (ungewertet). */
  function startLocalRound(myRound) {
    if (myRound !== S.roundSeq) return;
    S.serverMode = false;
    S.playerSymbol = 'X';
    S.aiSymbol = 'O';
    S.board = initialBoard();
    S.turn = 'player';
    S.roundOver = false;
    S.legal = legalMoves(S.board, S.playerSymbol);

    renderBoard([], -1);
    lockBoard(false);
    renderTurn();
  }

  function onCell(idx) {
    if (S.roundOver || S.turn !== 'player') return;
    if (S.legal.indexOf(idx) === -1) return;

    if (S.serverMode) {
      if (S.token) serverMove(idx);
      return;
    }
    localMove(idx, S.playerSymbol);
  }

  /** Lokaler Zug (Mensch oder KI) inklusive Folgelogik. */
  function localMove(idx, sym) {
    const flips = applyMove(S.board, idx, sym);
    if (!flips.length) return;

    S.legal = [];
    S.pass = null;
    renderBoard([idx].concat(flips), idx);

    const settled = settleLocal();
    if (settled === 'finished') {
      finishLocal();
      return;
    }

    if (S.turn === 'ai') {
      lockBoard(true);
      renderTurn();
      scheduleLocalAi();
      return;
    }
    // Mensch ist wieder dran (KI musste aussetzen).
    S.legal = legalMoves(S.board, S.playerSymbol);
    lockBoard(false);
    renderLegal();
    renderTurn();
  }

  function scheduleLocalAi() {
    const myRound = S.roundSeq;
    S.aiTimer = setTimeout(function () {
      if (myRound !== S.roundSeq || S.roundOver) return;
      const idx = localAiMove();
      if (idx < 0) {
        // Kein Zug: aussetzen und dem Menschen das Feld überlassen.
        if (settleLocal() === 'finished') { finishLocal(); return; }
        S.legal = legalMoves(S.board, S.playerSymbol);
        lockBoard(false);
        renderLegal();
        renderTurn();
        return;
      }
      localMove(idx, S.aiSymbol);
    }, Platform.motionMs ? Platform.motionMs(GAME_KEY, AI_DELAY, 70) : AI_DELAY);
  }

  /**
   * Nach einem Zug das Zugrecht verteilen.
   * @return {'active'|'finished'}
   */
  function settleLocal() {
    const moverSym = S.turn === 'ai' ? S.aiSymbol : S.playerSymbol;
    const oppSym = otherSym(moverSym);
    S.pass = null;

    if (legalMoves(S.board, oppSym).length) {
      S.turn = S.turn === 'ai' ? 'player' : 'ai';
      return 'active';
    }
    if (legalMoves(S.board, moverSym).length) {
      S.pass = oppSym; // Gegner setzt aus, ziehende Seite bleibt am Zug
      return 'active';
    }
    return 'finished';
  }

  function finishLocal() {
    const result = winnerOf(S.board);
    const outcome = result === 'draw'
      ? 'draw'
      : (result === S.playerSymbol ? 'win' : 'loss');
    endRound(outcome);
    showReversiResult(outcome, null, Platform.isGuest
      ? Result.guestNote()
      : 'Diese Runde lief ohne Serverprüfung – keine Punkte.');
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
