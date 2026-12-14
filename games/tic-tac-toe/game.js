/**
 * NEXUS Arcade – Tic-Tac-Toe (gegen KI)
 * ============================================================================
 * Vanilla JS (ES2020). Nutzt die Plattform-API aus assets/js/platform.js:
 *
 *   Platform.startSession(gameKey, difficulty) → Token | null  (Rundenstart)
 *   Platform.post('/ttt-move.php', { token, cell })            (Zug)
 *   Platform.submitResult(token, {})                           (Rundenende)
 *
 * WICHTIG: Angemeldete Spieler spielen gegen den SERVER. Brett, KI-Zug und
 * Ergebnis liegen in api/ttt-move.php; die Punktevergabe wertet nur diesen
 * Zustand aus. Damit lassen sich Siege nicht mehr per gefälschtem Ergebnis
 * einreichen. Gäste spielen weiterhin lokal (ungewertet).
 */
(function () {
  'use strict';

  // ------------------------------------------------------------ Konstanten

  const GAME_KEY = 'tic-tac-toe';
  const AI_DELAY = 400; // Denkpause der KI in ms (ca. 400 ms, leicht variierend)
  const QUICK_START_DELAY = 600; // Letzter Zug bleibt kurz sichtbar

  function aiDelay() {
    return Platform.motionMs ? Platform.motionMs(GAME_KEY, AI_DELAY, 100) : AI_DELAY;
  }

  const DIFF_LABELS = { easy: 'Leicht', medium: 'Mittel', hard: 'Schwer' };
  const RESULT_TITLES = { win: 'Sieg!', draw: 'Unentschieden', loss: 'Niederlage' };

  // Alle 8 Gewinnlinien (Reihen, Spalten, Diagonalen)
  const LINES = [
    [0, 1, 2], [3, 4, 5], [6, 7, 8],
    [0, 3, 6], [1, 4, 7], [2, 5, 8],
    [0, 4, 8], [2, 4, 6],
  ];

  // Fallback, falls platform.js (unerwartet) nicht geladen wurde – Spiel bleibt spielbar.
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
    roundNumber: 0,        // 1-basiert, zählt jede gestartete Runde dieser Seite
    roundSeq: 0,           // Generationszähler: verwirft veraltete async-Abläufe
    roundStartedAt: 0,     // Zeitpunkt des Rundenstarts (Mindestdauer beim Submit)
    board: Array(9).fill(null),
    playerSymbol: 'X',
    aiSymbol: 'O',
    turn: null,            // 'player' | 'ai' | null (Runde beendet)
    roundOver: false,
    throwRound: false,     // true = "Wurfrunde" auf hard (KI spielt zufällig)
    stats: { win: 0, draw: 0, loss: 0 }, // alle Runden dieser Seite-Session
    aiTimer: null,
    serverMode: false,     // true = Runde läuft serverseitig (gewertet)
    token: null,           // Session-Token der laufenden gewerteten Runde
  };

  let els = {};
  let cells = [];

  // ------------------------------------------------------------ Hilfsfunktionen

  const other = (sym) => (sym === 'X' ? 'O' : 'X');

  function emptyCells(b) {
    const out = [];
    for (let i = 0; i < 9; i++) if (!b[i]) out.push(i);
    return out;
  }

  function randomOf(arr) {
    return arr[Math.floor(Math.random() * arr.length)];
  }

  /** Spielstand auswerten: { over, winner ('X'|'O'|null), line (Array|null) } */
  function evaluate(b) {
    for (let i = 0; i < LINES.length; i++) {
      const line = LINES[i];
      if (b[line[0]] && b[line[0]] === b[line[1]] && b[line[0]] === b[line[2]]) {
        return { over: true, winner: b[line[0]], line: line };
      }
    }
    if (b.every(Boolean)) return { over: true, winner: null, line: null }; // Remis
    return { over: false, winner: null, line: null };
  }

  /** Index, der `symbol` eine vollständige Linie vervollständigt – sonst -1. */
  function findLineFor(b, symbol) {
    for (let i = 0; i < LINES.length; i++) {
      const line = LINES[i];
      const own = line.filter((idx) => b[idx] === symbol).length;
      const free = line.filter((idx) => !b[idx]);
      if (own === 2 && free.length === 1) return free[0];
    }
    return -1;
  }

  function randomMove() {
    return randomOf(emptyCells(S.board));
  }

  // ------------------------------------------------------------ Lokale KI (nur Gast)

  function easyMove() {
    return randomMove();
  }

  function mediumMove() {
    const win = findLineFor(S.board, S.aiSymbol);
    if (win !== -1) return win;
    if (Math.random() < 0.5) return randomMove(); // 50 %: kein Block-Check
    const block = findLineFor(S.board, S.playerSymbol);
    if (block !== -1) return block;
    return randomMove();
  }

  function minimaxScore(b, current, depth) {
    const res = evaluate(b);
    if (res.over) {
      if (!res.winner) return 0;
      return res.winner === S.aiSymbol ? 10 - depth : depth - 10;
    }
    const scores = [];
    for (let i = 0; i < 9; i++) {
      if (b[i]) continue;
      b[i] = current;
      scores.push(minimaxScore(b, other(current), depth + 1));
      b[i] = null;
    }
    return current === S.aiSymbol
      ? Math.max.apply(null, scores)
      : Math.min.apply(null, scores);
  }

  function bestMovesMinimax() {
    const b = S.board.slice();
    const moves = [];
    let best = -Infinity;
    for (let i = 0; i < 9; i++) {
      if (b[i]) continue;
      b[i] = S.aiSymbol;
      const score = minimaxScore(b, S.playerSymbol, 1);
      b[i] = null;
      if (score > best) { best = score; moves.length = 0; }
      if (score === best) moves.push(i);
    }
    return moves;
  }

  function chooseAiMove() {
    if (S.difficulty === 'easy') return easyMove();
    if (S.difficulty === 'medium') return mediumMove();
    if (S.throwRound) return easyMove();
    return randomOf(bestMovesMinimax());
  }

  // ------------------------------------------------------------ Server-Anbindung

  function tttRequest(payload) {
    if (typeof Platform.post !== 'function') return Promise.resolve({ ok: false });
    return Platform.post('/ttt-move.php', payload).catch(function () { return { ok: false }; });
  }

  function boardFromString(str) {
    return String(str || '').split('').map(function (ch) {
      return ch === '.' || ch === '' ? null : ch;
    });
  }

  async function startServerRound(myRound) {
    S.serverMode = true;
    S.turn = null;
    lockBoard(true);
    els.status.className = 'ttt-status is-ai';
    els.status.textContent = 'Runde wird vorbereitet…';
    els.hudTurn.textContent = '–';

    let token = null;
    try {
      token = await Platform.startSession(GAME_KEY, S.difficulty);
    } catch (e) { token = null; }
    if (myRound !== S.roundSeq) return;

    if (!token) {
      // Kein Token (Server/Netz nicht verfügbar) → ungewertet lokal spielen
      startLocalRound(myRound);
      return;
    }
    S.token = token;

    const res = await tttRequest({ token: token, cell: -1 });
    if (myRound !== S.roundSeq) return;

    if (!res || !res.ok) {
      Platform.toast((res && res.error) || 'Runde konnte nicht geladen werden.', 'error');
      S.token = null;
      startLocalRound(myRound);
      return;
    }
    applyServerState(res, myRound);
  }

  /** Brett/Zug/Ergebnis aus der Server-Antwort übernehmen. */
  function applyServerState(res, myRound) {
    S.playerSymbol = res.player_symbol || 'X';
    S.aiSymbol = res.ai_symbol || 'O';
    S.board = boardFromString(res.board);
    renderLegend();

    clearCells();
    const aiIdx = Number.isInteger(res.ai_move) ? res.ai_move : -1;
    for (let i = 0; i < 9; i++) {
      const sym = S.board[i];
      if (!sym) continue;
      if (i === aiIdx) {
        setTimeout(function () { placeMark(i, sym); }, aiDelay());
      } else {
        placeMark(i, sym);
      }
    }

    if (res.status === 'finished') {
      showServerResult(res, myRound);
      return;
    }

    S.roundOver = false;
    S.turn = res.turn === 'ai' ? 'ai' : 'player';
    lockBoard(S.turn !== 'player');
    renderTurn();
  }

  async function serverMove(idx) {
    if (!S.token) return;
    const myRound = S.roundSeq;

    // Sofortiges Feedback; der Server bestätigt den Zustand gleich darauf.
    placeMark(idx, S.playerSymbol);
    S.turn = 'ai';
    lockBoard(true);
    renderTurn();

    const res = await tttRequest({ token: S.token, cell: idx });
    if (myRound !== S.roundSeq) return;

    if (!res || !res.ok) {
      Platform.toast((res && res.error) || 'Zug konnte nicht gesendet werden.', 'error');
      // Zustand neu laden, damit Brett und Server wieder übereinstimmen
      const fresh = await tttRequest({ token: S.token, cell: -1 });
      if (myRound !== S.roundSeq) return;
      if (fresh && fresh.ok) {
        applyServerState(fresh, myRound);
      } else {
        S.turn = 'player';
        lockBoard(false);
        renderTurn();
      }
      return;
    }
    applyServerState(res, myRound);
  }

  /** Runde serverseitig beendet: Ergebnis anzeigen und genau einmal einreichen. */
  function showServerResult(res, myRound) {
    if (S.roundOver) return;
    S.roundOver = true;
    S.turn = null;
    lockBoard(true);
    renderTurn();

    const winner = res.winner;
    const outcome = winner === 'draw'
      ? 'draw'
      : (winner === S.playerSymbol ? 'win' : 'loss');

    if (Array.isArray(res.line)) {
      const cls = outcome === 'win' ? 'is-player' : 'is-ai';
      res.line.forEach(function (i) { cells[i].classList.add('ttt-win', cls); });
      els.board.classList.add('ttt-has-winner');
    } else {
      els.board.classList.add('ttt-draw');
    }

    S.stats[outcome]++;
    renderStats();
    const quickStarted = !!(Result && Result.quickNext && Result.quickNext({
      gameKey: GAME_KEY,
      tone: outcome === 'win' ? 'win' : (outcome === 'draw' ? 'draw' : 'loss'),
      title: RESULT_TITLES[outcome] || 'Runde beendet',
      quickStartDelay: QUICK_START_DELAY,
      quickStartReducedDelay: 120,
      action: beginRound,
    }));

    const token = S.token;
    S.token = null;
    if (token) submitVerifiedRound(token, myRound, outcome, quickStarted);
    else if (!quickStarted) showTttResult(outcome, null, Platform.isGuest
      ? Result.guestNote()
      : 'Diese Runde lief ohne Serverprüfung – keine Punkte.');
  }

  async function submitVerifiedRound(token, myRound, outcome, quickStarted) {
    // Der Server verlangt mindestens 3 s Rundenzeit (ganze Sekunden). Die
    // Session entsteht erst nach dem Start-Request, deshalb mit Puffer warten,
    // damit ehrliche schnelle Runden nicht an der Rundung scheitern.
    const elapsed = Date.now() - S.roundStartedAt;
    if (elapsed < 3600) {
      await new Promise(function (resolve) { setTimeout(resolve, 3600 - elapsed); });
    }

    // Auch wenn der Schnellstart schon eine neue Runde begonnen hat, wird die
    // alte Runde noch gewertet – die Belohnungen kommen als Toasts an.
    let awarded = null;
    try {
      awarded = await Platform.submitResult(token, {});
    } catch (e) {
      awarded = null;
    }
    if (quickStarted) {
      if (!awarded) Platform.toast('Die Wertung konnte nicht gespeichert werden.', 'error');
      return;
    }
    if (myRound !== S.roundSeq) return;
    showTttResult(outcome, awarded, awarded ? '' : 'Die Wertung konnte nicht gespeichert werden.');
  }

  // ------------------------------------------------------------ DOM & Rendering

  function init() {
    const root = document.querySelector('.gp-tictactoe');
    if (!root) return;

    // Direktlink aus der Rangliste (?difficulty=hard) übernimmt die Stufe.
    if (Platform.difficultyFromUrl) {
      S.difficulty = Platform.difficultyFromUrl(['easy', 'medium', 'hard'], S.difficulty);
    }

    els = {
      hudDiff: root.querySelector('#ttt-hud-diff'),
      hudRound: root.querySelector('#ttt-hud-round'),
      hudTurn: root.querySelector('#ttt-hud-turn'),
      diffWrap: root.querySelector('#ttt-diff-wrap'),
      diffGroup: root.querySelector('#ttt-diff-group'),
      status: root.querySelector('#ttt-status'),
      board: root.querySelector('#ttt-board'),
      legend: root.querySelector('#ttt-legend'),
      restart: root.querySelector('#ttt-restart'),
      statWin: root.querySelector('#ttt-stat-win'),
      statDraw: root.querySelector('#ttt-stat-draw'),
      statLoss: root.querySelector('#ttt-stat-loss'),
      statHint: root.querySelector('#ttt-stat-hint'),
    };
    // Nur die Zellen des KI-Bretts (das 1v1-Brett gehört zu versus.js)
    cells = Array.prototype.slice.call(els.board.querySelectorAll('.ttt-cell'));
    if (!els.board || cells.length !== 9) return;

    bindEvents();

    els.hudDiff.textContent = DIFF_LABELS[S.difficulty];
    renderStats();
    if (Platform.startGate) Platform.startGate(beginRound, { defer: Platform.directMatch });
    else beginRound();
  }

  function bindEvents() {
    els.board.addEventListener('click', function (e) {
      const cell = e.target.closest('.ttt-cell');
      if (!cell) return;
      onCellClick(Number(cell.dataset.index));
    });

    els.diffGroup.addEventListener('click', function (e) {
      const btn = e.target.closest('.diff-btn');
      if (!btn) return;
      setDifficulty(btn.dataset.diff);
    });

    els.restart.addEventListener('click', beginRound);
  }

  /** Zellen-Markierung setzen (mit Pop-in-Animation via CSS). */
  function placeMark(idx, sym) {
    S.board[idx] = sym;
    const cell = cells[idx];
    cell.textContent = '';
    const mark = document.createElement('span');
    mark.className = 'ttt-mark ' + (sym === 'X' ? 'ttt-mark-x' : 'ttt-mark-o');
    mark.textContent = sym;
    cell.appendChild(mark);
    cell.classList.add('filled');
    cell.setAttribute('aria-label', 'Feld ' + (idx + 1) + ' – ' + sym);
  }

  function clearCells() {
    cells.forEach(function (cell, i) {
      cell.className = 'ttt-cell';
      cell.textContent = '';
      cell.setAttribute('aria-label', 'Feld ' + (i + 1) + ' – leer');
    });
    els.board.classList.remove('ttt-has-winner', 'ttt-draw', 'ttt-locked');
  }

  function lockBoard(locked) {
    els.board.classList.toggle('ttt-locked', locked);
  }

  /** Zug-Status im HUD und über dem Brett aktualisieren. */
  function renderTurn() {
    const s = els.status;
    if (S.roundOver) {
      s.className = 'ttt-status is-done';
      s.textContent = 'Runde beendet';
      els.hudTurn.textContent = '–';
      return;
    }
    if (S.turn === 'player') {
      s.className = 'ttt-status is-player';
      s.innerHTML = 'Du bist am Zug <span class="ttt-sym">(' + S.playerSymbol + ')</span>';
      els.board.dataset.turn = S.playerSymbol;
      els.hudTurn.textContent = 'Du';
    } else if (S.turn === 'ai') {
      s.className = 'ttt-status is-ai';
      s.innerHTML = 'KI denkt<span class="ttt-dots" aria-hidden="true"><i></i><i></i><i></i></span>';
      els.board.dataset.turn = S.aiSymbol;
      els.hudTurn.textContent = 'KI';
    } else {
      s.className = 'ttt-status';
      s.textContent = 'Runde wird vorbereitet…';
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
    els.legend.innerHTML =
      'Du: <b class="you">' + S.playerSymbol + '</b> · KI: <b class="ki">' + S.aiSymbol + '</b>';
  }

  // ------------------------------------------------------------ Rundenablauf

  function beginRound() {
    if (Platform.hideStartGate) Platform.hideStartGate();
    S.roundSeq++;
    S.roundStartedAt = Date.now();
    const myRound = S.roundSeq;
    S.roundNumber++;
    clearTimeout(S.aiTimer);

    S.board = Array(9).fill(null);
    S.roundOver = false;
    S.turn = null;
    S.token = null;

    clearCells();
    Result.hide();
    els.hudRound.textContent = String(S.roundNumber);

    if (Platform.isGuest) {
      startLocalRound(myRound);
    } else {
      startServerRound(myRound);
    }
  }

  /** Gäste / Fallback: Runde komplett im Browser (ungewertet). */
  function startLocalRound(myRound) {
    S.serverMode = false;
    S.throwRound = S.difficulty === 'hard' && Math.random() < 0.01;
    const playerStarts = S.throwRound ? true : (S.roundNumber % 2 === 1);
    S.playerSymbol = playerStarts ? 'X' : 'O';
    S.aiSymbol = playerStarts ? 'O' : 'X';
    S.turn = 'player';

    renderLegend();
    lockBoard(false);
    renderTurn();

    if (!playerStarts) scheduleAiMove(myRound);
  }

  function setDifficulty(diff) {
    if (!DIFF_LABELS[diff] || diff === S.difficulty) return;
    S.difficulty = diff;
    els.hudDiff.textContent = DIFF_LABELS[diff];
    Array.prototype.forEach.call(els.diffGroup.querySelectorAll('.diff-btn'), function (btn) {
      btn.classList.toggle('active', btn.dataset.diff === diff);
    });
    beginRound(); // laufende Runde wird verworfen – OHNE Einreichung
  }

  /** Klick auf eine Zelle (während KI-Denkpause/Rundenende ignoriert). */
  function onCellClick(idx) {
    if (S.roundOver || S.turn !== 'player') return;
    if (!(idx >= 0 && idx <= 8) || S.board[idx]) return;

    if (S.serverMode && S.token) {
      serverMove(idx);
      return;
    }

    const myRound = S.roundSeq;
    placeMark(idx, S.playerSymbol);
    const res = evaluate(S.board);
    if (res.over) { finishLocalRound(res, myRound); return; }
    scheduleAiMove(myRound);
  }

  /** Lokale KI (Gast/Fallback) mit ca. 400 ms Denkpause. */
  function scheduleAiMove(myRound) {
    S.turn = 'ai';
    lockBoard(true);
    renderTurn();
    const delay = (Platform.reduceMotion && Platform.reduceMotion(GAME_KEY))
      ? aiDelay()
      : AI_DELAY + Math.round(Math.random() * 220);
    S.aiTimer = setTimeout(function () {
      if (myRound !== S.roundSeq || S.roundOver) return;
      const idx = chooseAiMove();
      placeMark(idx, S.aiSymbol);
      const res = evaluate(S.board);
      if (res.over) { finishLocalRound(res, myRound); return; }
      S.turn = 'player';
      lockBoard(false);
      renderTurn();
    }, delay);
  }

  /** Lokales Rundenende (ungewertet). */
  function finishLocalRound(res, myRound) {
    if (S.roundOver) return;
    S.roundOver = true;
    S.turn = null;
    clearTimeout(S.aiTimer);
    lockBoard(true);
    renderTurn();

    const outcome = res.winner
      ? (res.winner === S.playerSymbol ? 'win' : 'loss')
      : 'draw';

    if (res.line) {
      const cls = outcome === 'win' ? 'is-player' : 'is-ai';
      res.line.forEach(function (i) { cells[i].classList.add('ttt-win', cls); });
      els.board.classList.add('ttt-has-winner');
    } else {
      els.board.classList.add('ttt-draw');
    }

    S.stats[outcome]++;
    renderStats();
    showTttResult(outcome, null, Platform.isGuest
      ? Result.guestNote()
      : 'Diese Runde lief ohne Serverprüfung – keine Punkte.');
  }

  /** Gemeinsamer Result-Hub für KI-Partien. */
  function showTttResult(outcome, awarded, note) {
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
      quickStart: Platform.isGuest || !note,
      quickStartDelay: QUICK_START_DELAY,
      quickStartReducedDelay: 120,
      actions: [
        { label: 'Nächste Runde', variant: 'primary', onClick: beginRound },
        { label: 'Schwierigkeit wählen', onClick: focusDifficultyPicker },
      ],
    });
  }

  /** "Schwierigkeit wählen": zum Picker scrollen + kurzer Highlight-Puls. */
  function focusDifficultyPicker() {
    const reduced = !!(Platform.reduceMotion && Platform.reduceMotion(GAME_KEY));
    els.diffWrap.scrollIntoView({ behavior: reduced ? 'auto' : 'smooth', block: 'center' });
    els.diffGroup.classList.remove('ttt-pulse');
    void els.diffGroup.offsetWidth;
    els.diffGroup.classList.add('ttt-pulse');
    setTimeout(function () {
      els.diffGroup.classList.remove('ttt-pulse');
    }, reduced ? 150 : 1300);
  }

  // ------------------------------------------------------------ Einstieg

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
