/**
 * NEXUS Arcade – Schach gegen den Bot
 * ============================================================================
 * Spielt gegen die lokal gebündelte Stockfish-WASM-Engine. Schwierigkeits-
 * stufen (Leicht/Mittel/Schwer) oder Advanced-Modus mit frei wählbarer Elo.
 *
 * Zwei Spielarten:
 *   • Gewertet – mit Uhr für den Spieler, Elo in Bullet/Blitz/Schnellschach
 *   • Übungsspiel – kein Zeitlimit, Zug zurücknehmen erlaubt, ohne Wertung
 *
 * Der Bot hat nie ein Zeitlimit und antwortet direkt.
 */
(function () {
  'use strict';

  const P = window.Platform || {
    isGuest: true, user: null,
    startSession: async function () { return null; },
    submitResult: async function () { return null; },
    toast: function () {},
    confirm: async function () { return false; },
  };
  const C = window.ChessCore;
  const UI = window.ChessUI;
  if (!C || !UI) return;
  const Result = window.GameResult;

  const DIFF_ELO = { easy: 800, medium: 1500, hard: 2100 };
  const DIFF_LABEL = { easy: 'Leicht', medium: 'Mittel', hard: 'Schwer' };
  const PLAYER_COLOR = 'w';
  const DEFAULT_TC = { base: 300, inc: 3 };
  const LS = {
    elo: 'nexus_chess_elo',
    advanced: 'nexus_chess_advanced',
    diff: 'nexus_chess_diff',
    flip: 'nexus_chess_flip',
    mode: 'nexus_chess_bot_mode',
    base: 'nexus_chess_time_base',
    inc: 'nexus_chess_time_inc',
  };

  const S = {
    game: null,
    board: null,
    diff: 'medium',
    advanced: false,
    elo: 1500,
    flip: false,
    mode: 'rated',
    tc: { base: DEFAULT_TC.base, inc: DEFAULT_TC.inc },
    customOpen: false,
    selected: -1,
    targets: [],
    thinking: false,
    over: false,
    started: 0,
    token: null,
    flags: 0,
    endReason: null,
    sessionReq: null,
    generation: 0,
    submitted: false,
    engineFailed: false,
    clockMs: 0,
    clockRunning: false,
    clockLast: 0,
  };

  let el = {};
  let engineReady = false;

  function $(id) { return document.getElementById(id); }
  function sleep(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }

  function tcInfo() {
    return UI.timeControl(S.tc.base, S.tc.inc);
  }

  function loadPrefs() {
    try {
      const d = localStorage.getItem(LS.diff);
      if (d && DIFF_ELO[d]) S.diff = d;
      S.advanced = localStorage.getItem(LS.advanced) === '1';
      const e = parseInt(localStorage.getItem(LS.elo) || '', 10);
      if (e >= 500 && e <= 2800) S.elo = e;
      else S.elo = DIFF_ELO[S.diff];
      S.flip = localStorage.getItem(LS.flip) === '1';

      if (localStorage.getItem(LS.mode) === 'practice') S.mode = 'practice';
      const base = parseInt(localStorage.getItem(LS.base) || '', 10);
      const inc = parseInt(localStorage.getItem(LS.inc) || '', 10);
      if (base >= 60 && base <= 3600 && base % 60 === 0) S.tc.base = base;
      if (inc >= 0 && inc <= 60) S.tc.inc = inc;
    } catch (e) { /* localStorage gesperrt */ }
  }

  function savePrefs() {
    try {
      localStorage.setItem(LS.diff, S.diff);
      localStorage.setItem(LS.advanced, S.advanced ? '1' : '0');
      localStorage.setItem(LS.elo, String(S.elo));
      localStorage.setItem(LS.flip, S.flip ? '1' : '0');
      localStorage.setItem(LS.mode, S.mode);
      localStorage.setItem(LS.base, String(S.tc.base));
      localStorage.setItem(LS.inc, String(S.tc.inc));
    } catch (e) { /* ignore */ }
  }

  function effectiveElo() {
    return S.advanced ? S.elo : DIFF_ELO[S.diff];
  }

  /** Für die Wertung: Elo → Schwierigkeitsstufe (Advanced kann alles sein). */
  function scoringDifficulty() {
    if (!S.advanced) return S.diff;
    const e = S.elo;
    if (e < 1200) return 'easy';
    if (e < 1800) return 'medium';
    return 'hard';
  }

  function levelLabel() {
    if (S.advanced) return S.elo + ' Elo';
    return DIFF_LABEL[S.diff] + ' · ' + DIFF_ELO[S.diff] + ' Elo';
  }

  // ------------------------------------------------------------ Brett & Blick

  function findKingSquare(color) {
    const k = color === 'w' ? 'K' : 'k';
    for (let i = 0; i < 64; i++) if (S.game.pos.board[i] === k) return i;
    return -1;
  }

  function render() {
    if (!S.game) return;
    const inCheck = S.game.inCheck();
    S.board.render({
      pos: S.game.pos,
      lastMove: S.game.lastMove(),
      selected: S.selected,
      targets: S.targets,
      checkSquare: inCheck ? findKingSquare(S.game.turn()) : -1,
      locked: S.over || S.thinking || S.game.turn() !== PLAYER_COLOR,
    });

    UI.renderMoves(el.moves, el.movesEmpty, S.game.moves, S.game.moves.length - 1);
    el.moveCount.textContent = String(S.game.moves.length);

    UI.renderCaptured(el.capturedMe, S.game.captured.b, 'b');    // ich (weiß) habe schwarze Figuren geschlagen
    UI.renderCaptured(el.capturedBot, S.game.captured.w, 'w');   // Bot (schwarz) hat weiße Figuren geschlagen

    el.playerBot.classList.toggle('active', !S.over && S.game.turn() === 'b');
    el.playerMe.classList.toggle('active', !S.over && S.game.turn() === 'w');

    el.hudOpponent.textContent = 'Stockfish';
    el.hudLevel.textContent = S.advanced ? (S.elo + ' Elo') : DIFF_LABEL[S.diff];
    el.hudTurn.textContent = S.over ? '—' : (S.game.turn() === 'w' ? 'Du' : 'Bot');
    renderClock();
    updateStatus();
  }

  function updateStatus() {
    if (!S.game) return;
    const st = S.game.status();
    el.status.className = 'chess-status';
    if (S.over) {
      el.status.classList.add('is-done');
      el.status.textContent = 'Partie beendet – ' + (C.REASON_TEXT[S.endReason || st.reason] || '');
      return;
    }
    if (st.over) {
      el.status.classList.add('is-done');
      el.status.textContent = 'Partie beendet – ' + (C.REASON_TEXT[st.reason] || '');
      return;
    }
    if (S.thinking) {
      el.status.classList.add('is-ai');
      el.status.innerHTML = 'Stockfish denkt<span class="chess-dots" aria-hidden="true"><i></i><i></i><i></i></span>';
      return;
    }
    if (S.game.turn() === PLAYER_COLOR) {
      if (S.game.inCheck()) {
        el.status.classList.add('is-check');
        el.status.textContent = 'Schach! Du bist am Zug.';
      } else {
        el.status.textContent = 'Du bist am Zug.';
      }
    } else {
      el.status.classList.add('is-ai');
      el.status.textContent = 'Stockfish ist am Zug …';
    }
  }

  // ------------------------------------------------------------------- Uhr

  function renderClock() {
    if (!el.meClock) return;
    const practice = S.mode === 'practice';
    const info = tcInfo();

    el.botClock.textContent = '∞';
    el.botClock.title = 'Der Bot spielt ohne Zeitlimit';

    if (practice) {
      el.meClock.textContent = '∞';
      el.meClock.title = 'Übungsspiel – kein Zeitlimit';
      el.meClock.classList.remove('is-low', 'is-running');
      return;
    }

    el.meClock.textContent = UI.formatClock(S.clockMs);
    el.meClock.title = info.category_label + ' ' + info.label;
    el.meClock.classList.toggle('is-low', S.clockMs <= 30000 && !S.over);
    el.meClock.classList.toggle('is-running', !!S.clockRunning && !S.over);
  }

  function startClock() {
    S.clockMs = S.mode === 'practice' ? 0 : S.tc.base * 1000;
    // Die Uhr startet erst mit dem ersten eigenen Zug – wie im 1v1.
    S.clockRunning = false;
    S.clockLast = performance.now();
    renderClock();
  }

  function tickClock() {
    const now = performance.now();
    const delta = now - S.clockLast;
    S.clockLast = now;

    if (S.mode !== 'rated' || S.over || S.thinking || !S.game) return;
    if (S.game.turn() !== PLAYER_COLOR || !S.clockRunning) return;

    S.clockMs = Math.max(0, S.clockMs - delta);
    if (S.clockMs <= 0) {
      onTimeOut();
      return;
    }
    renderClock();
  }

  function onTimeOut() {
    if (S.over) return;
    S.over = true;
    S.thinking = false;
    S.clockRunning = false;
    S.endReason = 'timeout';
    S.selected = -1;
    S.targets = [];
    finishGame({ reason: 'timeout', result: '0-1', winner: 'b' });
  }

  // ---------------------------------------------------------------- Züge

  function onSquare(i) {
    if (!S.started || !S.game || S.over || S.thinking) return;
    if (S.game.turn() !== PLAYER_COLOR) return;

    // Klick auf ein erlaubtes Zielfeld?
    const target = S.targets.find(function (t) { return t.to === i; });
    if (target && S.selected >= 0) {
      if (target.promotion) {
        askPromotion(S.selected, i);
      } else {
        makePlayerMove(S.selected, i, null);
      }
      return;
    }

    const p = S.game.pos.board[i];
    if (p !== '.' && C.colorOf(p) === PLAYER_COLOR) {
      S.selected = i;
      S.targets = S.game.movesFrom(i);
    } else {
      S.selected = -1;
      S.targets = [];
    }
    render();
  }

  function makePlayerMove(from, to, promo) {
    const m = S.game.move(from, to, promo);
    if (!m) {
      P.toast('Dieser Zug ist nicht erlaubt.', 'error');
      S.selected = -1;
      S.targets = [];
      render();
      return;
    }
    if (m.ep) S.flags |= 1;
    if (m.castle) S.flags |= 2;
    if (m.promotion) S.flags |= 4;

    S.selected = -1;
    S.targets = [];
    render();

    const st = S.game.status();
    if (st.over) {
      finishGame(st);
      return;
    }

    // Inkrement nach dem eigenen Zug (auch beim ersten), dann läuft die Uhr
    // bis zum Bot-Zug weiter; während Stockfish denkt, steht sie still.
    if (S.mode === 'rated' && !S.over) {
      const now = performance.now();
      if (S.clockRunning) S.clockMs = Math.max(0, S.clockMs - (now - S.clockLast));
      S.clockMs += S.tc.inc * 1000;
      S.clockRunning = true;
      S.clockLast = now;
      renderClock();
    }

    botMove();
  }

  async function botMove() {
    const gen = S.generation;
    S.thinking = true;
    S.clockRunning = false;
    render();
    await sleep(Platform.motionMs ? Platform.motionMs('chess', 260, 60) : 260);
    if (gen !== S.generation) return;

    let result;
    try {
      result = await window.ChessEngine.bestMove(S.game.fen(), effectiveElo());
    } catch (e) {
      result = null;
    }
    if (gen !== S.generation) return;

    if (result && result.engine === false && !S.engineFailed) {
      S.engineFailed = true;
      el.botLabel.textContent = levelLabel() + ' · Ersatz-Bot';
    }

    let move = result && result.move;
    if (!move) {
      const legal = S.game.legalMoves();
      move = legal.length ? legal[Math.floor(Math.random() * legal.length)] : null;
    }

    S.thinking = false;
    if (move) {
      const applied = S.game.move(move.from, move.to, move.promo);
      if (!applied) {
        const legal = S.game.legalMoves();
        if (legal.length) S.game.move(legal[0].from, legal[0].to, legal[0].promo);
      }
    }
    S.clockRunning = S.mode === 'rated';
    S.clockLast = performance.now();
    render();

    const st = S.game.status();
    if (st.over) finishGame(st);
  }

  // ------------------------------------------------------------- Umwandlung

  function askPromotion(from, to) {
    el.promo.hidden = false;
    el.promoOptions.innerHTML = '';
    ['Q', 'R', 'B', 'N'].forEach(function (q) {
      const b = document.createElement('button');
      b.type = 'button';
      b.innerHTML = '<span class="chess-piece ' + PLAYER_COLOR + '">' + UI.pieceHtml(PLAYER_COLOR, q) + '</span>';
      b.setAttribute('aria-label', { Q: 'Dame', R: 'Turm', B: 'Läufer', N: 'Springer' }[q]);
      b.addEventListener('click', function () {
        el.promo.hidden = true;
        makePlayerMove(from, to, q);
      });
      el.promoOptions.appendChild(b);
    });
  }

  // ---------------------------------------------------------------- Partieende

  /** Einheitlicher Elo-Hinweis für Hub und Schnellstart-Toast. */
  function eloNote(awarded) {
    if (awarded && awarded.elo) {
      const d = Number(awarded.elo.delta) || 0;
      return awarded.elo.category_label + '-Elo: ' + awarded.elo.before + ' → ' + awarded.elo.after
        + ' (' + (d > 0 ? '+' : '') + d + ')';
    }
    return 'Elo nur im 1v1 – Bot-Partien geben Punkte und XP.';
  }

  function showChessResult(outcome, st, awarded, note) {
    const titles = { win: 'Sieg!', loss: 'Niederlage', draw: 'Remis' };
    const reasonText = (C.REASON_TEXT[st.reason] || '') + (st.result ? ' · ' + st.result : '');
    const actions = [{ label: 'Neue Partie', variant: 'primary', onClick: newGame }];
    if (S.mode === 'practice') {
      actions.push({ label: 'Spieleübersicht', href: P.url('games.php') });
    }
    Result.show({
      gameKey: 'chess',
      tone: outcome === 'win' ? 'win' : (outcome === 'draw' ? 'draw' : 'loss'),
      title: titles[outcome] || 'Partie beendet',
      subtitle: reasonText || 'Partie beendet.',
      stats: [
        { label: 'Modus', value: S.mode === 'practice' ? 'Übungsspiel' : 'Gewertet' },
        { label: 'Spielstärke', value: levelLabel() },
      ],
      rewardHtml: Result.rewardHtml(awarded),
      note: note,
      // Übungs- und Gastpartien dürfen schnell starten; gewertete Partien nur
      // mit erfolgreicher Wertung, damit kein Fehlerhinweis übersprungen wird.
      quickStart: P.isGuest || S.mode === 'practice' || !!awarded,
      quickStartDelay: 600,
      quickStartReducedDelay: 120,
      actions: actions,
      autoActions: S.mode !== 'practice',
    });
  }

  function finishGame(st) {
    S.over = true;
    S.thinking = false;
    S.clockRunning = false;
    S.endReason = st.reason;
    S.selected = -1;
    S.targets = [];
    const outcome = st.winner === null ? 'draw' : (st.winner === PLAYER_COLOR ? 'win' : 'loss');
    if (outcome === 'win' && st.reason === 'checkmate') S.flags |= 8;
    render();
    submitResult(outcome, st);
  }

  function submitResult(outcome, st) {
    if (S.submitted) return;
    S.submitted = true;
    S.clockRunning = false;
    renderClock();

    if (S.mode === 'practice') {
      showChessResult(outcome, st, null, 'Übungsspiel – keine Punkte, kein Elo.');
      return;
    }

    if (P.isGuest || !S.token) {
      showChessResult(outcome, st, null, P.isGuest
        ? 'Gastmodus – Ergebnisse und Elo werden nicht gespeichert.'
        : 'Diese Partie lief ohne Serverprüfung – keine Punkte.');
      return;
    }

    const info = tcInfo();
    const generation = S.generation;
    // Bei aktivem Schnellstart beginnt die nächste Partie sofort; die Wertung
    // der alten Partie läuft im Hintergrund weiter.
    const quickTitles = { win: 'Sieg!', loss: 'Niederlage', draw: 'Remis' };
    const quickStarted = !!(window.GameResult && GameResult.quickNext && GameResult.quickNext({
      gameKey: 'chess',
      tone: outcome === 'win' ? 'win' : (outcome === 'draw' ? 'draw' : 'loss'),
      title: quickTitles[outcome] || 'Partie beendet',
      quickStartDelay: 600,
      quickStartReducedDelay: 120,
      action: newGame,
    }));
    // Nur die Zugliste geht an den Server – Ausgang, Matt-Art und Sonderzüge
    // leitet er selbst aus dem Nachspielen ab.
    const moveList = S.game.moves.map(function (m) {
      return { from: C.squareName(m.from), to: C.squareName(m.to), promo: m.promo || null };
    });
    P.submitResult(S.token, {
      moves: moveList,
      reason: st.reason || '',
    }).then(function (a) {
      // Beim Schnellstart läuft bereits eine neue Partie; die Wertung der alten
      // Partie wird trotzdem abgeschlossen und das Elo als Toast gemeldet.
      if (quickStarted) {
        if (!a) {
          P.toast('Die Wertung konnte nicht gespeichert werden.', 'error');
          return;
        }
        if (a.ratings) UI.updateRatings(a.ratings);
        // Auch Bot-Partien ohne Elo brauchen einen sichtbaren Hinweis, damit die
        // Wertung beim Schnellstart nicht stillschweigend endet.
        P.toast(eloNote(a), 'info');
        return;
      }
      if (generation !== S.generation) return;
      if (!a) {
        showChessResult(outcome, st, null, 'Die Wertung konnte nicht gespeichert werden.');
        return;
      }
      const note = eloNote(a);

      if (a.ratings) UI.updateRatings(a.ratings);
      highlightRatingCategory(info.category);
      showChessResult(outcome, st, a, note);
    }).catch(function () {
      if (quickStarted) {
        P.toast('Die Wertung konnte nicht gespeichert werden.', 'error');
        return;
      }
      if (generation !== S.generation) return;
      showChessResult(outcome, st, null, 'Die Wertung konnte nicht gespeichert werden.');
    });
  }

  // ------------------------------------------------------------------ Aktionen

  function newGame() {
    if (P.hideStartGate) P.hideStartGate();
    S.generation++;
    const gen = S.generation;
    S.game = new C.Game();
    S.selected = -1;
    S.targets = [];
    S.thinking = false;
    S.over = false;
    S.flags = 0;
    S.endReason = null;
    S.submitted = false;
    S.started = Date.now();
    S.token = null;
    S.engineFailed = false;

    Result.hide();
    el.promo.hidden = true;
    el.botLabel.textContent = levelLabel();
    el.playerBot.classList.remove('active');
    el.status.className = 'chess-status';
    el.moves.innerHTML = '';
    el.movesEmpty.hidden = false;
    el.moveCount.textContent = '0';
    el.capturedMe.innerHTML = '';
    el.capturedBot.innerHTML = '';

    startClock();
    render();

    if (!P.isGuest && S.mode === 'rated') {
      S.sessionReq = P.startSession('chess', scoringDifficulty(), {
        bot_elo: effectiveElo(),
        time_control: { base_seconds: S.tc.base, increment_seconds: S.tc.inc },
      }).then(function (token) {
        if (gen === S.generation) S.token = token || null;
      }).catch(function () { /* ohne Token spielen */ });
    }
  }

  async function onDrawOffer() {
    if (!S.game || S.over || S.thinking) return;
    const ok = await P.confirm(
      'Remis anbieten? Der Bot nimmt an, wenn die Stellung ausgeglichen ist.',
      { ok: 'Anbieten', cancel: 'Abbrechen' }
    );
    if (!ok) return;

    P.toast('Remis-Angebot wird geprüft …', 'info');
    const score = await window.ChessEngine.evaluate(S.game.fen(), 10);
    if (S.over) return;
    if (score === null || score === undefined) {
      P.toast('Der Bot lehnt ab – spiel weiter!', 'error');
      return;
    }
    // score ist aus Sicht der am Zug befindlichen Seite
    if (Math.abs(score) <= 60) {
      finishGame({ reason: 'draw', result: '1/2-1/2', winner: null });
    } else {
      P.toast('Der Bot lehnt das Remis ab – die Stellung ist zu interessant!', 'error');
    }
  }

  async function onResign() {
    if (!S.game || S.over) return;
    const ok = await P.confirm('Wirklich aufgeben? Der Bot gewinnt damit.', { ok: 'Aufgeben', cancel: 'Weiterspielen' });
    if (!ok || S.over) return;
    finishGame({ reason: 'resign', result: '0-1', winner: 'b' });
  }

  function onUndo() {
    if (S.mode !== 'practice' || !S.game || S.over || S.thinking) return;
    if (S.game.moves.length < 2) {
      P.toast('Noch kein Zug zum Zurücknehmen.', 'info');
      return;
    }
    S.game.undo(2);
    S.selected = -1;
    S.targets = [];
    render();
  }

  // ------------------------------------------------------- Zeit-/Modus-Auswahl

  function highlightRatingCategory(category) {
    document.querySelectorAll('#chess-ratings .chess-rating-item').forEach(function (item) {
      const key = (item.querySelector('[data-chess-rating]') || {}).dataset;
      item.classList.toggle('is-active', S.mode === 'rated' && key && key.chessRating === category);
    });
  }

  function syncTimeControls() {
    const info = tcInfo();
    const practice = S.mode === 'practice';

    if (el.timeGroup) {
      let presetActive = false;
      Array.prototype.forEach.call(el.timeGroup.querySelectorAll('[data-base]'), function (b) {
        const match = Number(b.dataset.base) === S.tc.base && Number(b.dataset.inc) === S.tc.inc;
        b.classList.toggle('active', match);
        if (match) presetActive = true;
      });
      const customBtn = el.timeGroup.querySelector('[data-time-custom]');
      if (customBtn) customBtn.classList.toggle('active', !presetActive || S.customOpen);
    }

    if (el.custom) el.custom.hidden = !S.customOpen || practice;
    if (el.timeRow) el.timeRow.hidden = practice;
    if (el.timeNote) {
      el.timeNote.hidden = practice;
      el.timeNote.textContent = info.category_label + ' · ' + info.label + ' · Punkte, kein Elo';
    }
    if (el.practiceNote) el.practiceNote.hidden = !practice;
    if (el.undo) el.undo.hidden = !practice;

    if (el.minInput) el.minInput.value = String(Math.round(S.tc.base / 60));
    if (el.incInput) el.incInput.value = String(S.tc.inc);

    Array.prototype.forEach.call(document.querySelectorAll('#chess-bot-mode [data-bot-mode]'), function (b) {
      b.classList.toggle('active', b.dataset.botMode === S.mode);
    });

    if (el.meLabel) {
      el.meLabel.textContent = practice ? 'Weiß · Übungsspiel' : 'Weiß · ' + info.category_label + ' ' + info.label;
    }
    highlightRatingCategory(info.category);
    renderClock();
  }

  function setTimeControl(base, inc) {
    S.tc.base = Math.min(3600, Math.max(60, Math.round(base / 60) * 60));
    S.tc.inc = Math.min(60, Math.max(0, Math.round(inc)));
    S.customOpen = false;
    savePrefs();
    syncTimeControls();
    newGame();
  }

  function setMode(mode) {
    S.mode = mode === 'practice' ? 'practice' : 'rated';
    savePrefs();
    syncTimeControls();
    newGame();
  }

  // ------------------------------------------------------------------- Init

  function bind() {
    el = {
      board: $('chess-board'),
      status: $('chess-status'),
      newBtn: $('chess-new'),
      undo: $('chess-undo'),
      draw: $('chess-draw'),
      resign: $('chess-resign'),
      flip: $('chess-flip'),
      moves: $('chess-moves'),
      movesEmpty: $('chess-moves-empty'),
      moveCount: $('chess-move-count'),
      capturedMe: $('chess-captured-me'),
      capturedBot: $('chess-captured-bot'),
      playerBot: $('chess-player-bot'),
      playerMe: $('chess-player-me'),
      botLabel: $('chess-bot-label'),
      meLabel: $('chess-me-label'),
      botClock: $('chess-bot-clock'),
      meClock: $('chess-me-clock'),
      hudOpponent: $('chess-hud-opponent'),
      hudLevel: $('chess-hud-level'),
      hudTurn: $('chess-hud-turn'),
      diffGroup: $('chess-diff-group'),
      advancedToggle: $('chess-advanced-toggle'),
      advanced: $('chess-advanced'),
      elo: $('chess-elo'),
      eloOut: $('chess-elo-out'),
      promo: $('chess-promo'),
      promoOptions: $('chess-promo-options'),
      loading: $('chess-board-loading'),
      setup: $('chess-setup'),
      botMode: $('chess-bot-mode'),
      timeRow: $('chess-bot-time-row'),
      timeGroup: $('chess-bot-time-group'),
      custom: $('chess-bot-custom'),
      minInput: $('chess-bot-min'),
      incInput: $('chess-bot-inc'),
      applyCustom: $('chess-bot-apply'),
      timeNote: $('chess-bot-time-note'),
      practiceNote: $('chess-practice-note'),
    };
  }

  function syncControls() {
    if (el.diffGroup) {
      Array.prototype.forEach.call(el.diffGroup.querySelectorAll('[data-diff]'), function (b) {
        b.classList.toggle('active', !S.advanced && b.dataset.diff === S.diff);
      });
    }
    el.advancedToggle.classList.toggle('active', S.advanced);
    el.advancedToggle.setAttribute('aria-expanded', String(S.advanced));
    el.advanced.hidden = !S.advanced;
    el.elo.value = String(S.elo);
    el.eloOut.textContent = S.elo + ' Elo';
    el.botLabel.textContent = levelLabel();
    syncTimeControls();
  }

  // ------------------------------------------------ Selbsteinschätzung (Start-Elo)

  function initSelfAssessment() {
    const range = $('chess-self-elo');
    const out = $('chess-self-elo-out');
    const save = $('chess-self-save');
    if (!range || !out || !save) return;

    range.addEventListener('input', function () {
      out.textContent = range.value + ' Elo';
    });

    save.addEventListener('click', async function () {
      save.disabled = true;
      const res = await P.post('/chess-rating.php', { rating: parseInt(range.value, 10) });
      if (!res || !res.ok) {
        save.disabled = false;
        P.toast((res && res.error) || 'Spielstärke konnte nicht gespeichert werden.', 'error');
        return;
      }
      P.toast(res.message || 'Spielstärke gespeichert.', 'success');
      window.location.reload();
    });
  }

  function applyCustomTime() {
    const minutes = parseInt(el.minInput.value, 10);
    const inc = parseInt(el.incInput.value, 10);
    if (!(minutes >= 1 && minutes <= 60)) {
      P.toast('Minuten müssen zwischen 1 und 60 liegen.', 'error');
      el.minInput.focus();
      return;
    }
    if (!(inc >= 0 && inc <= 60)) {
      P.toast('Das Inkrement muss zwischen 0 und 60 Sekunden liegen.', 'error');
      el.incInput.focus();
      return;
    }
    setTimeControl(minutes * 60, inc);
  }

  function init() {
    if (!$('chess-board')) return;
    bind();
    loadPrefs();
    // Direktlink aus der Rangliste (?difficulty=hard) übernimmt die Stufe.
    if (P.difficultyFromUrl) {
      const urlDiff = P.difficultyFromUrl(['easy', 'medium', 'hard'], S.diff);
      if (urlDiff !== S.diff) {
        S.diff = urlDiff;
        S.advanced = false;
        S.elo = DIFF_ELO[S.diff];
      }
    }
    initSelfAssessment();

    S.board = UI.createBoard(el.board, { onSquare: onSquare });
    S.board.setFlip(S.flip);
    S.game = new C.Game();
    syncControls();
    render();

    el.newBtn.addEventListener('click', newGame);
    el.undo.addEventListener('click', onUndo);
    el.resign.addEventListener('click', onResign);
    el.draw.addEventListener('click', onDrawOffer);
    el.flip.addEventListener('click', function () {
      S.flip = !S.flip;
      S.board.setFlip(S.flip);
      savePrefs();
      render();
    });

    el.botMode.addEventListener('click', function (e) {
      const b = e.target.closest('[data-bot-mode]');
      if (!b || b.dataset.botMode === S.mode) return;
      setMode(b.dataset.botMode);
    });

    el.diffGroup.addEventListener('click', function (e) {
      const b = e.target.closest('[data-diff]');
      if (!b) return;
      S.diff = b.dataset.diff;
      S.advanced = false;
      S.elo = DIFF_ELO[S.diff];
      savePrefs();
      syncControls();
      newGame();
    });

    el.advancedToggle.addEventListener('click', function () {
      S.advanced = !S.advanced;
      if (S.advanced) S.elo = S.elo || DIFF_ELO[S.diff];
      savePrefs();
      syncControls();
      newGame();
    });

    el.elo.addEventListener('input', function () {
      S.elo = parseInt(el.elo.value, 10) || 1500;
      el.eloOut.textContent = S.elo + ' Elo';
      el.botLabel.textContent = levelLabel();
      el.hudLevel.textContent = S.elo + ' Elo';
      savePrefs();
    });
    el.elo.addEventListener('change', function () { newGame(); });

    el.setup.addEventListener('click', function (e) {
      const eloBtn = e.target.closest('[data-elo]');
      if (eloBtn) {
        S.elo = parseInt(eloBtn.dataset.elo, 10);
        S.advanced = true;
        savePrefs();
        syncControls();
        newGame();
        return;
      }

      const timeBtn = e.target.closest('[data-base]');
      if (timeBtn) {
        setTimeControl(Number(timeBtn.dataset.base), Number(timeBtn.dataset.inc));
        return;
      }

      const customBtn = e.target.closest('[data-time-custom]');
      if (customBtn) {
        S.customOpen = !S.customOpen;
        syncTimeControls();
        if (S.customOpen && el.minInput) el.minInput.focus();
      }
    });

    if (el.applyCustom) el.applyCustom.addEventListener('click', applyCustomTime);
    [el.minInput, el.incInput].forEach(function (input) {
      if (!input) return;
      input.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
          e.preventDefault();
          applyCustomTime();
        }
      });
    });

    // Engine im Hintergrund vorladen (blockiert die UI nicht)
    el.loading.hidden = false;
    window.ChessEngine.init().then(function (ok) {
      engineReady = !!ok;
      el.loading.hidden = true;
      if (!ok) {
        el.botLabel.textContent = levelLabel() + ' · Ersatz-Bot';
      }
    });

    setInterval(tickClock, 200);
    if (P.startGate) P.startGate(newGame, { defer: P.directMatch });
    else newGame();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
