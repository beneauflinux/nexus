/**
 * NEXUS Arcade – Pong
 * ============================================================
 * Deterministische Simulation mit 120 Hz. Der Client zeichnet nur und
 * zeichnet Schlägerziele als {tick, y} auf; der Server spielt die Partie
 * mit derselben Engine in PHP nach und vergibt Punkte, Erfolge und Bestwerte.
 *
 * Vanilla JS · nutzt window.Platform, window.GameResult und window.PongEngine.
 */
(function () {
  'use strict';

  const root = document.getElementById('pong-root');
  if (!root) return;

  const Engine = window.PongEngine;
  if (!Engine) return;

  const P = window.Platform || {
    isGuest: true,
    post: async function () { return { ok: false }; },
    get: async function () { return null; },
    submitResult: async function () { return null; },
    toast: function () {},
    url: function (path) { return '/' + path; },
  };
  const Result = window.GameResult || null;
  const $ = function (id) { return document.getElementById(id); };

  const GAME_KEY = 'pong';
  const W = 960;
  const H = 540;
  const SCALE = 1000;
  const TICK_MS = 1000 / 120;
  const MIN_SCORED_SECONDS = 3;
  const MIN_SCORED_TICKS = MIN_SCORED_SECONDS * 120;
  const PAUSE_TIMEOUT_MS = 60000;
  const LS_CONTROLS = 'nexus_pong_controls';
  const CONTROL_MODES = ['keyboard', 'wheel', 'mouse'];
  const CONTROL_LABELS = { keyboard: 'Tastatur', wheel: 'Mausrad', mouse: 'Mausbewegung' };
  const WHEEL_STEP = 18000;
  const DIFF_LABELS = { easy: 'Leicht', medium: 'Mittel', hard: 'Schwer', boss: 'Boss' };
  const MODES = ['ai', 'local', 'online'];

  const stage = $('pong-stage');
  const resultMount = stage;
  const canvas = $('pong-canvas');
  if (!stage || !canvas) return;
  const ctx = canvas.getContext('2d');
  if (!ctx) return;

  const pauseOverlay = $('pong-pause-overlay');
  const pauseCountdown = $('pong-pause-countdown');
  const pauseEndBtn = $('pong-pause-menu');
  const startBtn = $('pong-start');
  const pauseBtn = $('pong-pause');
  const restartBtn = $('pong-restart');
  const finishBtn = $('pong-finish');
  const controlHint = $('pong-control-hint');
  const controlInputs = root.querySelectorAll('input[name="pong-control"]');
  const fullBtn = $('pong-full');
  const diffGroup = $('pong-diff');
  const tabBot = $('pong-tab-ai');
  const tabPlayers = $('pong-tab-vs');
  const modeBot = $('pong-mode-ai');
  const modePlayers = $('pong-mode-vs');
  const vsBackBtn = $('pong-vs-back');

  const serverBests = (function () {
    try {
      const parsed = JSON.parse(root.getAttribute('data-bests') || '{}');
      return parsed && typeof parsed === 'object' ? parsed : {};
    } catch (e) { return {}; }
  })();

  const LOOKS = Object.assign({
    board_bg: '#0b1220', board_line: '#2a3b55', board_edge: '#334155',
    paddle_left: '#34d399', paddle_right: '#fbbf24', paddle_edge: '#0b1220',
    ball: '#f8fafc', ball_edge: '#0b1220',
  }, (function () {
    try {
      const parsed = JSON.parse(root.getAttribute('data-looks') || '{}');
      return parsed && typeof parsed === 'object' ? parsed : {};
    } catch (e) { return {}; }
  })());

  // Effekt-Slot: rein sichtbare Leuchtspur am Ball. Puffer und Zustand liegen
  // außerhalb von S und der Simulation (auch im lokalen 1v1 rein lokal).
  const FX_IDS = ['trail', 'comet', 'aurora'];
  const FX = {
    trail: window.GameEffects ? window.GameEffects.createTrail(12) : null,
    lastX: NaN,
    lastY: NaN,
  };

  function effectActive() {
    return window.GameEffects ? window.GameEffects.effectId(root, FX_IDS, 'pong') : '';
  }

  function clearEffectTrail() {
    if (FX.trail) FX.trail.clear();
    FX.lastX = NaN;
    FX.lastY = NaN;
  }

  const params = new URLSearchParams(window.location.search);
  const bossOwned = root.getAttribute('data-boss-owned') === '1';
  const bossTarget = Math.max(0, parseInt(root.getAttribute('data-boss-target') || '20', 10) || 20);
  const bossMaxAgainst = Math.max(0, parseInt(root.getAttribute('data-boss-max-against') || '0', 10) || 0);
  const bossEliteRequired = Math.max(0, parseInt(root.getAttribute('data-boss-elite') || '100', 10) || 100);
  const bossEliteMaxAgainst = Math.max(0, parseInt(root.getAttribute('data-boss-elite-max-against') || '10', 10) || 10);

  function initialDifficulty() {
    const fromUrl = params.get('difficulty');
    if (fromUrl && DIFF_LABELS[fromUrl] && (fromUrl !== 'boss' || bossOwned)) return fromUrl;
    const active = diffGroup ? diffGroup.querySelector('.diff-btn.active[data-diff]') : null;
    const key = active ? active.getAttribute('data-diff') : '';
    if (key && DIFF_LABELS[key] && (key !== 'boss' || bossOwned)) return key;
    return 'medium';
  }

  const S = {
    difficulty: initialDifficulty(),
    daily: params.get('daily') === '1' && !P.isGuest,
    dailyDifficulty: '',
    mode: 'ai',
    view: 'bot',          // bot | players (Auswahl-Tab der Seite)
    cfg: Engine.config('medium', 'ai'),
    seed: 0,
    rng: null,
    state: null,
    token: null,
    phase: 'idle',        // idle | starting | running | paused | over
    inputs: [],
    ticks: 0,
    target: H * SCALE / 2,
    lastRecordedTarget: H * SCALE / 2,
    startedAt: 0,
    acc: 0,
    last: 0,
    dpr: 1,
    finishing: false,
    endReason: '',
    pausedAt: 0,
    pauseTimer: null,
    pauseTicker: null,
    pauseTimeoutMs: PAUSE_TIMEOUT_MS,
    winNoticeShown: false,
    eliteNoticeShown: false,
    leaveSubmitted: false,
    controlMode: 'keyboard',
    bests: Object.assign({ easy: 0, medium: 0, hard: 0, boss: 0 }, serverBests),
    bossTarget: bossTarget,
    bossMaxAgainst: bossMaxAgainst,
    bossEliteRequired: bossEliteRequired,
    bossEliteMaxAgainst: bossEliteMaxAgainst,
    bossOwned: bossOwned,
    pointerActive: false,
    pointerId: null,
    keys: { up: false, down: false },
  };

  // ---------------------------------------------------------------- Hilfen

  function bestFor(diff) {
    // Gäste spielen ohne Punkte und ohne Bestwert.
    if (P.isGuest) return 0;
    const n = Number(S.bests[diff] || 0);
    return Number.isFinite(n) && n > 0 ? n : 0;
  }

  function applyBests(bests) {
    if (!bests || typeof bests !== 'object') return;
    ['easy', 'medium', 'hard', 'boss'].forEach(function (key) {
      const n = Number(bests[key]);
      if (Number.isFinite(n) && n >= 0) S.bests[key] = n;
    });
    refreshUi();
  }

  function sideNames() {
    return S.mode === 'ai'
      ? { left: 'Du', right: 'KI' }
      : { left: 'Spieler 1', right: 'Spieler 2' };
  }

  function targetFor(diff) {
    if (diff === S.difficulty && Number(S.cfg.target_goals) > 0) return Number(S.cfg.target_goals);
    return diff === 'boss' ? S.bossTarget : 7;
  }

  function formatDuration(seconds) {
    const total = Math.max(0, Math.round(seconds));
    const m = Math.floor(total / 60);
    const s = total % 60;
    return m > 0 ? m + ':' + String(s).padStart(2, '0') + ' min' : total + ' s';
  }

  function focusCanvas() {
    try { canvas.focus({ preventScroll: true }); } catch (e) { /* egal */ }
  }

  // ---------------------------------------------------------------- Steuerung

  function loadControls() {
    try {
      const saved = localStorage.getItem(LS_CONTROLS);
      if (saved && CONTROL_MODES.indexOf(saved) !== -1) S.controlMode = saved;
    } catch (e) { S.controlMode = 'keyboard'; }
  }

  function storeControls() {
    try { localStorage.setItem(LS_CONTROLS, S.controlMode); } catch (e) { /* egal */ }
  }

  function applyControls() {
    controlInputs.forEach(function (input) {
      input.checked = input.value === S.controlMode;
    });
    if (controlHint) {
      controlHint.textContent = 'Steuerung: ' + (CONTROL_LABELS[S.controlMode] || 'Tastatur') + ' · P = Pause';
    }
    clearKeys();
    S.pointerActive = false;
    S.pointerId = null;
  }

  function localWon() {
    const s = S.state;
    if (!s) return false;
    if (S.cfg && S.cfg.end_at_target) return s.done === true && s.winner === 'left';
    if (S.difficulty === 'boss') return !!(s.win_achieved || s.elite_achieved);
    return !!s.win_achieved;
  }

  function localFlags() {
    const s = S.state || {};
    let flags = 0;
    if (Number(s.max_rally) >= Number((S.cfg && S.cfg.rally_flag) || 15)) flags |= 1;
    if (S.difficulty === 'boss' && s.elite_achieved) flags |= 2;
    return flags;
  }

  // ---------------------------------------------------------------- Zustand

  function resetRound() {
    clearEffectTrail();
    clearPauseTimers();
    S.pausedAt = 0;
    if (pauseCountdown) pauseCountdown.hidden = true;
    S.rng = Engine.createRng(S.seed | 0);
    S.state = Engine.initState(S.rng, S.cfg);
    S.inputs = [];
    S.ticks = 0;
    S.target = H * SCALE / 2;
    S.lastRecordedTarget = H * SCALE / 2;
    S.state.left_target = S.target;
    S.acc = 0;
    S.last = 0;
    S.finishing = false;
    S.endReason = '';
    S.winNoticeShown = false;
    S.eliteNoticeShown = false;
    S.leaveSubmitted = false;
    S.pointerActive = false;
    S.pointerId = null;
    S.keys.up = false;
    S.keys.down = false;
  }

  function syncDiffButtons() {
    const locked = S.daily || S.phase !== 'idle';
    if (diffGroup) {
      diffGroup.querySelectorAll('.diff-btn').forEach(function (btn) {
        if (btn.tagName === 'A') {
          btn.style.pointerEvents = locked ? 'none' : '';
          btn.setAttribute('aria-disabled', locked ? 'true' : 'false');
          if (locked) btn.setAttribute('tabindex', '-1');
          else btn.removeAttribute('tabindex');
          return;
        }
        const key = btn.getAttribute('data-diff');
        const on = key === S.difficulty;
        btn.classList.toggle('active', on);
        btn.setAttribute('aria-pressed', on ? 'true' : 'false');
        btn.disabled = locked;
      });
      diffGroup.querySelectorAll('[data-best-for]').forEach(function (el) {
        const key = el.getAttribute('data-best-for');
        el.textContent = bestFor(key) + ' P';
      });
    }

    const bestMeta = $('pong-best-meta');
    if (bestMeta) bestMeta.textContent = DIFF_LABELS[S.difficulty] || 'Mittel';
    const bestEl = $('pong-best');
    if (bestEl) bestEl.textContent = String(bestFor(S.difficulty));

    const bossGoal = $('pong-boss-goal');
    if (bossGoal) bossGoal.hidden = S.difficulty !== 'boss';

    const goalNote = $('pong-menu-note');
    if (goalNote) {
      goalNote.textContent = S.daily
        ? 'Tages-Challenge · ' + (DIFF_LABELS[S.dailyDifficulty || S.difficulty] || 'Mittel') + ' · ein Versuch'
        : (S.difficulty === 'boss'
          ? 'Boss · endlos · ' + S.bossTarget + ' Punkte ohne Gegentor · Meister ' + S.bossEliteRequired + ' mit max. ' + S.bossEliteMaxAgainst + ' Gegentoren'
          : 'Gegen Bot · endlos · ' + targetFor(S.difficulty) + ' Punkte sichern den Sieg');
    }
    const startLabel = $('pong-start-label');
    if (startLabel) startLabel.textContent = S.daily ? 'Tages-Challenge starten' : 'Start';
    if (startBtn) startBtn.disabled = S.phase !== 'idle';
  }

  function updateHud() {
    const s = S.state;
    const names = sideNames();
    const leftName = $('pong-score-name-left');
    const rightName = $('pong-score-name-right');
    if (leftName) leftName.textContent = names.left;
    if (rightName) rightName.textContent = names.right;
    if (s) {
      const left = $('pong-score-left');
      const right = $('pong-score-right');
      const rally = $('pong-rally');
      const speed = $('pong-speed');
      if (left) left.textContent = String(s.score_left);
      if (right) right.textContent = String(s.score_right);
      if (rally) rally.textContent = String(s.rally_hits || 0);
      if (speed) {
        const base = S.cfg.base_speed || 4200;
        const mult = s.speed > 0 ? s.speed / base : 1;
        speed.textContent = mult.toFixed(1).replace('.', ',') + '×';
      }
    }
    const bestEl = $('pong-best');
    if (bestEl) bestEl.textContent = String(bestFor(S.difficulty));
    const bestMeta = $('pong-best-meta');
    if (bestMeta) bestMeta.textContent = DIFF_LABELS[S.difficulty] || 'Mittel';

    if (pauseBtn) {
      const active = S.phase === 'running' || S.phase === 'paused';
      pauseBtn.disabled = !active;
      pauseBtn.textContent = S.phase === 'paused' ? 'Weiter' : 'Pause';
      pauseBtn.setAttribute('aria-pressed', S.phase === 'paused' ? 'true' : 'false');
    }
    if (restartBtn) restartBtn.disabled = !(S.phase === 'running' || S.phase === 'paused');
    if (finishBtn) {
      finishBtn.hidden = S.daily;
      finishBtn.disabled = S.daily || !(S.phase === 'running' || S.phase === 'paused');
    }
    if (pauseEndBtn) pauseEndBtn.hidden = S.daily;
  }

  function refreshUi() {
    syncDiffButtons();
    updateHud();
  }

  function setView(view) {
    if (S.phase === 'starting') return;
    const players = view === 'players';
    // Eine laufende Runde wird pausiert, bevor ihre Bühne verborgen wird.
    if (players && S.phase === 'running') setPaused(true);
    S.view = players ? 'players' : 'bot';
    [[tabBot, !players], [tabPlayers, players]].forEach(function (pair) {
      const btn = pair[0];
      const on = pair[1];
      if (!btn) return;
      btn.classList.toggle('active', on);
      btn.setAttribute('aria-selected', on ? 'true' : 'false');
      btn.tabIndex = on ? 0 : -1;
    });
    if (modeBot) modeBot.hidden = players;
    if (modePlayers) modePlayers.hidden = !players;
    if (!players) window.requestAnimationFrame(fitCanvas);
  }
  function showPauseOverlay() { if (pauseOverlay) pauseOverlay.hidden = false; }
  function hidePauseOverlay() { if (pauseOverlay) pauseOverlay.hidden = true; }

  function clearPauseTimers() {
    if (S.pauseTimer) { window.clearTimeout(S.pauseTimer); S.pauseTimer = null; }
    if (S.pauseTicker) { window.clearInterval(S.pauseTicker); S.pauseTicker = null; }
  }

  function updatePauseCountdown() {
    if (!pauseCountdown) return;
    if (S.phase !== 'paused' || !S.pausedAt) {
      pauseCountdown.hidden = true;
      return;
    }
    pauseCountdown.hidden = false;
    const left = Math.max(0, Math.ceil((S.pauseTimeoutMs - (Date.now() - S.pausedAt)) / 1000));
    pauseCountdown.textContent = 'Runde endet automatisch in ' + left + ' s.';
  }

  function schedulePauseTimeout() {
    if (S.pauseTimer) { window.clearTimeout(S.pauseTimer); S.pauseTimer = null; }
    if (S.phase !== 'paused' || !S.pausedAt) return;
    const remaining = Math.max(0, S.pauseTimeoutMs - (Date.now() - S.pausedAt));
    S.pauseTimer = window.setTimeout(function () {
      S.pauseTimer = null;
      checkPauseTimeout();
    }, remaining + 20);
  }

  function checkPauseTimeout() {
    if (S.phase !== 'paused' || !S.pausedAt) return;
    if (Date.now() - S.pausedAt >= S.pauseTimeoutMs) {
      endRun('pause_timeout');
    } else {
      schedulePauseTimeout();
    }
  }

  function pauseRound() {
    if (S.view !== 'bot' || S.phase !== 'running') return false;
    clearEffectTrail();
    S.phase = 'paused';
    S.acc = 0;
    S.last = 0;
    clearKeys();
    S.pointerActive = false;
    S.pointerId = null;
    S.pausedAt = Date.now();
    showPauseOverlay();
    updatePauseCountdown();
    schedulePauseTimeout();
    if (!S.pauseTicker) {
      S.pauseTicker = window.setInterval(updatePauseCountdown, 250);
    }
    return true;
  }

  function resumeRound() {
    if (S.phase !== 'paused') return false;
    clearPauseTimers();
    S.pausedAt = 0;
    if (pauseCountdown) pauseCountdown.hidden = true;
    S.phase = 'running';
    S.acc = 0;
    S.last = 0;
    hidePauseOverlay();
    focusCanvas();
    return true;
  }

  function hideDailyBanner() {
    const banner = $('pong-daily-banner');
    if (banner) banner.hidden = true;
  }

  async function loadDailyMeta() {
    if (P.isGuest || !P.get) return null;
    let res = null;
    try {
      res = await P.get('/daily.php?game_key=pong');
    } catch (e) {
      return null;
    }
    if (!res || !res.ok) return null;

    const banner = $('pong-daily-banner');
    if (banner) banner.hidden = !S.daily;
    const streak = $('pong-daily-streak');
    if (streak) streak.textContent = String((res.streak && res.streak.current) || 0);
    const cd = $('pong-daily-countdown');
    if (cd && Number.isFinite(Number(res.ends_in))) {
      cd.setAttribute('data-ends-in', String(res.ends_in));
    }

    const entry = res.games && res.games[0] ? res.games[0] : null;
    if (entry && entry.difficulty && DIFF_LABELS[entry.difficulty]) {
      S.dailyDifficulty = entry.difficulty;
      if (S.phase === 'idle') {
        S.difficulty = entry.difficulty;
        S.cfg = Engine.config(S.difficulty, S.mode, S.daily);
        resetRound();
        refreshUi();
        draw();
      }
    }
    return entry;
  }

  // ---------------------------------------------------------------- Start / Ende

  async function startRun() {
    if (S.phase !== 'idle') return;

    S.phase = 'starting';
    refreshUi();

    let token = null;
    let seed = 0;
    let cfg = Engine.config(S.difficulty, S.mode, S.daily);

    if (!P.isGuest) {
      try {
        const res = await P.post('/pong-start.php', {
          difficulty: S.difficulty,
          daily: S.daily,
        });
        if (res && res.ok && res.token) {
          token = res.token;
          seed = res.seed >>> 0;
          if (res.config) cfg = res.config;
          if (res.config && MODES.indexOf(res.config.mode) !== -1) S.mode = res.config.mode;
          if (res.difficulty && DIFF_LABELS[res.difficulty]) S.difficulty = res.difficulty;
          S.daily = !!res.daily;
          if (Number(cfg.boss_target) > 0) S.bossTarget = Number(cfg.boss_target);
          if (cfg.boss_max_against !== undefined) S.bossMaxAgainst = Math.max(0, Number(cfg.boss_max_against) || 0);
          if (Number(cfg.boss_elite) > 0) S.bossEliteRequired = Number(cfg.boss_elite);
          if (cfg.boss_elite_max_against !== undefined) S.bossEliteMaxAgainst = Math.max(0, Number(cfg.boss_elite_max_against) || 0);
          applyBests(res.bests);
          if (S.daily) loadDailyMeta();
          else hideDailyBanner();
        } else if (res && res.error) {
          S.phase = 'idle';
          refreshUi();
          if (S.daily) showDailyNotice(res.error);
          else P.toast(res.error, 'error');
          return;
        }
      } catch (e) { /* ohne Session weiterspielen */ }
    }

    if (!token && S.daily) {
      S.phase = 'idle';
      refreshUi();
      showDailyNotice('Die Tages-Challenge konnte nicht gestartet werden. Bitte versuche es erneut.');
      return;
    }
    if (!token && S.difficulty === 'boss') {
      S.phase = 'idle';
      refreshUi();
      P.toast('Der Boss-Modus braucht eine angemeldete, freigeschaltete Runde.', 'error');
      return;
    }
    if (!token) {
      seed = (Math.random() * 4294967296) >>> 0;
      cfg = Engine.config(S.difficulty, S.mode, false);
      S.daily = false;
    }

    S.cfg = cfg;
    S.cfg.end_at_target = !!cfg.end_at_target;
    S.seed = seed;
    S.token = token;
    S.phase = 'running';
    S.startedAt = Date.now();
    resetRound();
    hidePauseOverlay();
    refreshUi();
    draw();
    focusCanvas();
  }

  function restartRun() {
    if (S.phase !== 'running' && S.phase !== 'paused') return;
    resetRound();
    S.phase = 'running';
    S.startedAt = Date.now();
    hidePauseOverlay();
    refreshUi();
    draw();
    focusCanvas();
  }

  function setPaused(paused) {
    // Solange die Bot-Bühne verborgen ist, darf keine Runde laufen oder weiterlaufen.
    if (S.view !== 'bot') return;
    if (paused) {
      if (!pauseRound()) return;
    } else {
      if (!resumeRound()) return;
    }
    refreshUi();
    draw();
  }

  function endRun(reason) {
    if (S.phase !== 'running' && S.phase !== 'paused') return;
    if (S.finishing) return;
    clearPauseTimers();
    S.pausedAt = 0;
    if (pauseCountdown) pauseCountdown.hidden = true;
    S.endReason = reason || 'manual';
    clearEffectTrail();
    S.phase = 'over';
    S.acc = 0;
    S.last = 0;
    clearKeys();
    S.pointerActive = false;
    S.pointerId = null;
    hidePauseOverlay();
    refreshUi();
    draw();
    finishRun();
  }

  function toIdle() {
    if (S.phase === 'running' || S.phase === 'starting' || S.phase === 'paused') return;
    clearPauseTimers();
    S.pausedAt = 0;
    if (pauseCountdown) pauseCountdown.hidden = true;
    S.phase = 'idle';
    S.token = null;
    S.daily = false;
    if (Result && typeof Result.hide === 'function') Result.hide();
    hidePauseOverlay();
    hideDailyBanner();
    resetRound();
    refreshUi();
    draw();
  }

  function startNewRound() {
    if (S.phase !== 'over') return;
    clearPauseTimers();
    S.phase = 'idle';
    S.token = null;
    if (Result && typeof Result.hide === 'function') Result.hide();
    hidePauseOverlay();
    resetRound();
    refreshUi();
    startRun();
  }

  async function finishRun() {
    if (S.finishing) return;
    S.finishing = true;
    clearPauseTimers();

    const elapsed = (Date.now() - S.startedAt) / 1000;
    const reason = S.endReason || (S.cfg.end_at_target ? 'natural' : 'manual');
    if (reason === 'pagehide') return;
    let awarded = null;
    let note = '';
    const token = S.token;
    const endTick = Math.max(0, S.ticks | 0);

    if (P.isGuest) {
      note = 'Gastmodus – Punkte, Bestwerte und Rangliste werden nicht gespeichert.';
      updateHud();
    } else if (!token) {
      note = 'Diese Runde lief ohne Serverprüfung – keine Punkte.';
    } else if (endTick < MIN_SCORED_TICKS || elapsed < MIN_SCORED_SECONDS) {
      note = 'Runde unter ' + MIN_SCORED_SECONDS + ' Sekunden – nicht gewertet.';
    } else {
      S.token = null;
      awarded = await P.submitResult(token, { inputs: S.inputs, end_tick: endTick });
      if (awarded) applyBests(awarded.bests);
      else note = 'Die Wertung konnte nicht gespeichert werden.';
    }

    if (S.phase !== 'over') return;
    if (S.endReason === 'pause_timeout' && !note) {
      note = 'Pause zu lange – die Runde wurde automatisch beendet.';
    }
    showResult(awarded, note);
  }

  function showResult(awarded, note) {
    if (!Result || typeof Result.show !== 'function') return;
    const s = S.state;
    const boss = S.difficulty === 'boss';
    const names = sideNames();
    const won = awarded && typeof awarded.won === 'boolean' ? awarded.won : localWon();
    // Bit 1 = lange Rallye, Bit 2 = Boss-Meister (100 Punkte, max. 10 Gegentore).
    const flags = awarded && awarded.flags !== undefined && awarded.flags !== null
      ? Number(awarded.flags) || 0
      : localFlags();
    const bossEliteWon = boss && won && ((flags & 2) !== 0);
    const durationSeconds = awarded && Number.isFinite(Number(awarded.elapsed))
      ? Number(awarded.elapsed)
      : S.ticks / 120;
    const title = S.daily
      ? 'Tages-Challenge beendet'
      : (boss
        ? (won ? (bossEliteWon ? 'Boss-Meister' : 'Boss bezwungen') : 'Boss-Runde beendet')
        : (won ? 'Sieg' : 'Runde beendet'));
    const tone = boss ? (won ? 'win' : 'neutral') : (won ? 'win' : (S.daily ? 'loss' : 'neutral'));
    const autoEnded = S.endReason === 'pause_timeout' || S.endReason === 'pagehide';

    const stats = [
      { label: names.left, value: s.score_left },
      { label: names.right, value: s.score_right },
      { label: 'Längste Rallye', value: s.max_rally },
      { label: 'Schlägertreffer', value: s.hits },
      { label: 'Dauer', value: formatDuration(durationSeconds) },
    ];
    if (boss) {
      stats.push({ label: 'Boss-Ziel', value: S.bossTarget });
      stats.push({ label: 'Meister-Ziel', value: S.bossEliteRequired });
      stats.push({ label: 'Meister erreicht', value: bossEliteWon ? 'Ja' : '–' });
    }
    stats.push({ label: 'Bestwert · ' + (DIFF_LABELS[S.difficulty] || 'Mittel'), value: bestFor(S.difficulty) });

    const actions = [];
    if (S.daily) {
      actions.push({
        label: 'Normale Runde',
        variant: 'primary',
        onClick: function () { S.daily = false; startNewRound(); },
      });
    } else {
      actions.push({
        label: 'Neue Runde',
        variant: 'primary',
        onClick: startNewRound,
      });
    }
    actions.push({ label: 'Beenden', onClick: toIdle });

    Result.show({
      mount: resultMount,
      gameKey: GAME_KEY,
      difficulty: S.difficulty,
      daily: S.daily,
      dailyRank: S.daily,
      tone: tone,
      title: title,
      subtitle: names.left + ' ' + s.score_left + ' : ' + s.score_right + ' ' + names.right + ' · ' + (DIFF_LABELS[S.difficulty] || 'Mittel'),
      stats: stats,
      rewardHtml: typeof Result.rewardHtml === 'function' ? Result.rewardHtml(awarded) : '',
      note: note,
      quickStart: !S.daily && !autoEnded && (P.isGuest || !!awarded),
      quickStartDelay: 350,
      quickStartReducedDelay: 90,
      actions: actions,
      // Der Ergebnis-Hub ruft onClose auch beim Klick auf eine Aktion auf,
      // noch bevor deren onClick läuft. Deshalb erst im nächsten Task prüfen,
      // ob die Runde wirklich nur geschlossen wurde.
      onClose: function () {
        setTimeout(function () {
          if (S.phase === 'over') { S.daily = false; toIdle(); }
        }, 0);
      },
    });
  }

  function showDailyNotice(message) {
    if (!Result || typeof Result.show !== 'function') return;
    Result.show({
      mount: resultMount,
      gameKey: GAME_KEY,
      difficulty: S.difficulty,
      daily: true,
      tone: 'neutral',
      kicker: 'Tages-Challenge',
      title: 'Tages-Challenge',
      subtitle: 'Heute für alle dieselbe KI-Stufe · ein Versuch pro Tag',
      note: message || 'Dein heutiger Versuch ist bereits gewertet.',
      actions: [{
        label: 'Normale Runde',
        onClick: function () { S.daily = false; toIdle(); },
      }],
      onClose: function () {
        setTimeout(function () {
          if (S.phase !== 'running' && S.phase !== 'starting') { S.daily = false; toIdle(); }
        }, 0);
      },
    });
  }

  // ---------------------------------------------------------------- Tick

  function tickOnce() {
    if (S.phase !== 'running') return;

    if (S.controlMode === 'keyboard' && !S.pointerActive) {
      let next = S.target;
      if (S.keys.up && !S.keys.down) next -= S.cfg.player_speed;
      else if (S.keys.down && !S.keys.up) next += S.cfg.player_speed;
      S.target = Engine.clampPaddle(next);
    }

    if (S.target !== S.lastRecordedTarget) {
      S.inputs.push({ tick: S.ticks, y: S.target });
      S.lastRecordedTarget = S.target;
      S.state.left_target = S.target;
    }

    Engine.step(S.state, S.rng, S.cfg, S.mode);
    S.ticks++;

    // Nur die Tages-Challenge endet automatisch (festes Match bis 7 Punkte).
    if (S.cfg.end_at_target && S.state.done) {
      endRun('natural');
      return;
    }

    // Endlos: Siegmarken melden, aber die Runde läuft weiter.
    if (!S.cfg.end_at_target) {
      if (S.difficulty === 'boss') {
        if (S.state.win_achieved && !S.winNoticeShown) {
          S.winNoticeShown = true;
          P.toast('Boss besiegt – weiterspielen für den Meister-Titel.', 'success');
        }
        if (S.state.elite_achieved && !S.eliteNoticeShown) {
          S.eliteNoticeShown = true;
          P.toast('Boss-Meister erreicht – die Runde läuft weiter.', 'success');
        }
      } else if (S.state.win_achieved && !S.winNoticeShown) {
        S.winNoticeShown = true;
        P.toast('Sieg gesichert – weiterspielen oder Runde beenden.', 'success');
      }
    }
    updateHud();
  }

  function loop(ts) {
    window.requestAnimationFrame(loop);
    if (S.phase === 'running') {
      if (!S.last) S.last = ts;
      let dt = ts - S.last;
      S.last = ts;
      if (dt < 0) dt = 0;
      if (dt > 100) dt = 100;
      S.acc += dt;
      let steps = 0;
      while (S.acc >= TICK_MS && S.phase === 'running' && steps < 12) {
        S.acc -= TICK_MS;
        steps++;
        tickOnce();
      }
      if (steps >= 12) S.acc = 0;
    } else {
      S.last = 0;
      S.acc = 0;
    }
    draw();
  }

  // ---------------------------------------------------------------- Zeichnen

  function fitCanvas() {
    const dpr = Math.min(2, window.devicePixelRatio || 1);
    S.dpr = dpr;
    canvas.width = Math.round(W * dpr);
    canvas.height = Math.round(H * dpr);
    draw();
  }

  function roundRect(x, y, w, h, r) {
    const radius = Math.min(r, w / 2, h / 2);
    ctx.beginPath();
    ctx.moveTo(x + radius, y);
    ctx.lineTo(x + w - radius, y);
    ctx.quadraticCurveTo(x + w, y, x + w, y + radius);
    ctx.lineTo(x + w, y + h - radius);
    ctx.quadraticCurveTo(x + w, y + h, x + w - radius, y + h);
    ctx.lineTo(x + radius, y + h);
    ctx.quadraticCurveTo(x, y + h, x, y + h - radius);
    ctx.lineTo(x, y + radius);
    ctx.quadraticCurveTo(x, y, x + radius, y);
    ctx.closePath();
  }

  function drawPaddle(side, cy, color) {
    const w = (Number(S.cfg.paddle_w) || 14000) / SCALE;
    const h = (Number(S.cfg.paddle_h) || 96000) / SCALE;
    const cx = (side === 'right' ? Number(S.cfg.right_x) || 930000 : Number(S.cfg.left_x) || 30000) / SCALE;
    const x = cx - w / 2;
    const y = Math.max(0, Math.min(H - h, cy - h / 2));
    roundRect(x, y, w, h, 4);
    ctx.fillStyle = color;
    ctx.fill();
    ctx.lineWidth = 1.5;
    ctx.strokeStyle = LOOKS.paddle_edge;
    ctx.stroke();
  }

  /** Zeichnet die Ballspur verblassend hinter dem Ball. Gibt true zurück, wenn sichtbar. */
  function drawEffectTrail(effect, ballR) {
    const trail = FX.trail;
    if (!trail || trail.size() < 2) return false;
    const glow = LOOKS.effect_glow || LOOKS.ball || '#f8fafc';
    const core = LOOKS.effect_core || LOOKS.ball || '#f8fafc';
    const maxAlpha = effect === 'comet' ? 0.5 : 0.45;
    let drawn = false;
    ctx.save();
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';
    let prevX = 0;
    let prevY = 0;
    let hasPrev = false;
    trail.forEach(function (x, y, i, n) {
      const k = (i + 1) / n;
      if (hasPrev) {
        ctx.globalAlpha = maxAlpha * k * 0.85;
        ctx.strokeStyle = effect === 'aurora' && i % 3 === 0
          ? '#a78bfa'
          : (effect === 'comet' && i > n - 4 ? core : glow);
        ctx.lineWidth = ballR * (effect === 'comet' ? 1.55 : 1.15) * (0.35 + 0.65 * k);
        ctx.beginPath();
        ctx.moveTo(prevX, prevY);
        ctx.lineTo(x, y);
        ctx.stroke();
        drawn = true;
      }
      if (effect === 'comet' && i < n - 2 && i % 2 === 0) {
        ctx.globalAlpha = maxAlpha * 0.75 * k;
        ctx.fillStyle = core;
        ctx.beginPath();
        ctx.arc(x + Math.sin(i * 2.1) * ballR * 0.9, y + Math.cos(i * 1.7) * ballR * 0.9,
          Math.max(0.8, ballR * 0.24), 0, Math.PI * 2);
        ctx.fill();
      } else if (effect === 'aurora' && i % 2 === 1) {
        ctx.globalAlpha = maxAlpha * 0.4 * k;
        ctx.fillStyle = i % 4 === 1 ? glow : '#a78bfa';
        ctx.beginPath();
        ctx.arc(x, y, Math.max(1, ballR * 0.55 * k), 0, Math.PI * 2);
        ctx.fill();
      }
      prevX = x;
      prevY = y;
      hasPrev = true;
    });
    ctx.restore();
    return drawn;
  }

  function draw() {
    if (!ctx || !S.state) return;
    const dpr = S.dpr || 1;
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    ctx.clearRect(0, 0, W, H);

    ctx.fillStyle = LOOKS.board_bg;
    ctx.fillRect(0, 0, W, H);

    ctx.strokeStyle = LOOKS.board_edge;
    ctx.lineWidth = 2;
    ctx.strokeRect(1, 1, W - 2, H - 2);

    ctx.save();
    ctx.strokeStyle = LOOKS.board_line;
    ctx.lineWidth = 2;
    ctx.setLineDash([10, 10]);
    ctx.beginPath();
    ctx.moveTo(W / 2, 14);
    ctx.lineTo(W / 2, H - 14);
    ctx.stroke();
    ctx.restore();

    ctx.save();
    ctx.strokeStyle = LOOKS.board_line;
    ctx.lineWidth = 2;
    ctx.beginPath();
    ctx.arc(W / 2, H / 2, 58, 0, Math.PI * 2);
    ctx.stroke();
    ctx.restore();

    const s = S.state;
    drawPaddle('left', s.left_y / SCALE, LOOKS.paddle_left);
    drawPaddle('right', s.right_y / SCALE, LOOKS.paddle_right);

    const bx = s.ball_x / SCALE;
    const by = s.ball_y / SCALE;
    const ballR = (Number(S.cfg.ball_r) || 7000) / SCALE;

    // Leuchtspur: nur bei laufender Runde, bei Aufschlag/Punkt ohne alte Spur.
    const effect = effectActive();
    if (effect && S.phase === 'running' && FX.trail) {
      if (Number.isFinite(FX.lastX) && Math.hypot(bx - FX.lastX, by - FX.lastY) > 120) FX.trail.clear();
      FX.trail.push(bx, by, 2);
      FX.lastX = bx;
      FX.lastY = by;
      const shown = drawEffectTrail(effect, ballR);
      if (shown) window.GameEffects.markApplied(root, effect);
      else window.GameEffects.markApplied(root, '');
    } else {
      clearEffectTrail();
      if (window.GameEffects) window.GameEffects.markApplied(root, '');
    }

    ctx.beginPath();
    ctx.arc(bx, by, ballR, 0, Math.PI * 2);
    ctx.fillStyle = LOOKS.ball;
    ctx.fill();
    ctx.lineWidth = 1.5;
    ctx.strokeStyle = LOOKS.ball_edge;
    ctx.stroke();
  }

  // ---------------------------------------------------------------- Eingabe

  function keyDir(key) {
    if (key === 'ArrowUp' || key === 'w' || key === 'W') return 'up';
    if (key === 'ArrowDown' || key === 's' || key === 'S') return 'down';
    return '';
  }

  function clearKeys() {
    S.keys.up = false;
    S.keys.down = false;
  }

  function updatePointerTarget(ev) {
    const rect = canvas.getBoundingClientRect();
    if (rect.height <= 0) return;
    let ratio = (ev.clientY - rect.top) / rect.height;
    if (ratio < 0) ratio = 0;
    if (ratio > 1) ratio = 1;
    S.target = Engine.clampPaddle(Math.round(ratio * H * SCALE));
  }

  document.addEventListener('keydown', function (ev) {
    const tag = ev.target && ev.target.tagName ? ev.target.tagName : '';
    if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return;
    if (S.view !== 'bot') return;

    if (ev.key === 'p' || ev.key === 'P') {
      if (S.phase === 'running' || S.phase === 'paused') {
        ev.preventDefault();
        setPaused(S.phase === 'running');
      }
      return;
    }
    if (ev.key === 'Escape' && root.classList.contains('pong-fs') && !document.fullscreenElement) {
      // Fester Vollbild-Fallback ohne Browser-Vollbild: Escape beendet ihn.
      ev.preventDefault();
      exitFullscreen();
      return;
    }
    if (ev.key === 'Escape') {
      if (S.phase === 'running') {
        ev.preventDefault();
        setPaused(true);
      } else if (S.phase === 'paused') {
        ev.preventDefault();
        setPaused(false);
      }
      return;
    }

    const dir = keyDir(ev.key);
    if (!dir) return;
    if (S.controlMode !== 'keyboard') return;
    if (S.phase === 'running') {
      ev.preventDefault();
      S.keys[dir] = true;
    }
  });

  document.addEventListener('keyup', function (ev) {
    const dir = keyDir(ev.key);
    if (dir) S.keys[dir] = false;
  });

  window.addEventListener('blur', function () {
    clearKeys();
    S.pointerActive = false;
    S.pointerId = null;
    if (S.phase === 'running') setPaused(true);
  });

  document.addEventListener('visibilitychange', function () {
    if (document.hidden) {
      clearKeys();
      S.pointerActive = false;
      S.pointerId = null;
      if (S.phase === 'running') setPaused(true);
    } else {
      fitCanvas();
      if (S.phase === 'paused') checkPauseTimeout();
    }
  });

  /**
   * Verlässt der Spieler die Seite, wird die laufende Runde einmal per
   * keepalive-Anfrage eingereicht. Zu kurze Runden (< 3 s) werden wie beim
   * normalen Abschluss nicht gewertet. Die Tages-Challenge zählt als Versuch
   * (Teilnahme vor dem Matchende = Niederlage).
   */
  function submitOnLeave(ev) {
    // BFCache: Die Seite bleibt am Leben und wird beim Zurücknavigieren
    // wiederhergestellt; dann wird die Runde nicht eingereicht.
    if (ev && ev.persisted) return;
    if (S.leaveSubmitted) return;
    if (S.phase !== 'running' && S.phase !== 'paused') return;
    if (P.isGuest || !S.token) return;
    const endTick = Math.max(0, S.ticks | 0);
    const elapsed = (Date.now() - S.startedAt) / 1000;
    if (endTick < MIN_SCORED_TICKS || elapsed < MIN_SCORED_SECONDS) return;
    const token = S.token;
    S.leaveSubmitted = true;
    S.token = null;
    clearPauseTimers();
    S.pausedAt = 0;
    S.endReason = 'pagehide';
    S.phase = 'over';
    S.finishing = true;
    const csrfMeta = document.querySelector('meta[name="csrf-token"]');
    const csrf = csrfMeta ? (csrfMeta.getAttribute('content') || '') : '';
    const base = P.apiBase || '/api';
    // Kompaktes Eingabeformat: hält den keepalive-Rumpf unter der
    // 64-KiB-Grenze der Browser, auch bei vielen Mausbewegungen.
    let payload;
    try {
      payload = { inputs_pack: Engine.packInputs(S.inputs), end_tick: endTick };
    } catch (e) {
      payload = { inputs: S.inputs, end_tick: endTick };
    }
    try {
      fetch(base + '/submit-score.php', {
        method: 'POST',
        keepalive: true,
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'X-Requested-With': 'fetch',
          'X-CSRF-Token': csrf,
        },
        body: JSON.stringify({
          token: token,
          result: payload,
        }),
      }).catch(function () {});
    } catch (e) { /* egal */ }
  }
  window.addEventListener('pagehide', submitOnLeave);
  window.addEventListener('beforeunload', submitOnLeave);
  window.addEventListener('pageshow', function (ev) {
    if (!ev.persisted) return;
    fitCanvas();
    if (S.phase === 'paused') checkPauseTimeout();
  });

  canvas.addEventListener('wheel', function (ev) {
    if (S.phase !== 'running' || S.view !== 'bot' || S.controlMode !== 'wheel') return;
    ev.preventDefault();
    let delta = Number(ev.deltaY) || 0;
    if (ev.deltaMode === 1) delta *= 33;
    else if (ev.deltaMode === 2) delta *= 540;
    if (!delta) return;
    S.target = Engine.clampPaddle(Math.round(S.target + (delta / 100) * WHEEL_STEP));
  }, { passive: false });

  canvas.addEventListener('pointerdown', function (ev) {
    if (S.phase !== 'running') return;
    ev.preventDefault();
    S.pointerActive = true;
    S.pointerId = ev.pointerId;
    updatePointerTarget(ev);
    try { canvas.setPointerCapture(ev.pointerId); } catch (e) { /* egal */ }
    focusCanvas();
  });

  canvas.addEventListener('pointermove', function (ev) {
    if (S.phase !== 'running' || S.view !== 'bot') return;
    // Mausbewegung: Der Schläger folgt dem Zeiger ohne Klicken oder Ziehen.
    if (S.controlMode === 'mouse' && ev.pointerType !== 'touch') {
      ev.preventDefault();
      updatePointerTarget(ev);
      return;
    }
    if (!S.pointerActive || ev.pointerId !== S.pointerId) return;
    ev.preventDefault();
    updatePointerTarget(ev);
  });

  function endPointer(ev) {
    if (!S.pointerActive || ev.pointerId !== S.pointerId) return;
    S.pointerActive = false;
    S.pointerId = null;
  }
  canvas.addEventListener('pointerup', endPointer);
  canvas.addEventListener('pointercancel', endPointer);
  canvas.addEventListener('lostpointercapture', endPointer);
  canvas.addEventListener('contextmenu', function (ev) { ev.preventDefault(); });

  // ---------------------------------------------------------------- Vollbild

  // Die Shell wird auch ohne Element-Vollbild (iPhone/iPad) fest über die Seite
  // gelegt. HUD und Werkzeugleiste bleiben sichtbar, damit man im Vollbild
  // starten, pausieren und beenden kann.
  function layoutFullscreen() {
    const main = root.querySelector('.pong-main');
    if (!main) { fitCanvas(); return; }
    if (!root.classList.contains('pong-fs')) {
      root.style.removeProperty('--pong-stage-width');
      fitCanvas();
      return;
    }
    const rect = main.getBoundingClientRect();
    const width = Math.max(160, Math.min(rect.width, rect.height * (16 / 9)));
    root.style.setProperty('--pong-stage-width', Math.floor(width) + 'px');
    fitCanvas();
  }

  // Fester Modus ohne Browser-Vollbild (iPhone/iPad). Ein fehlgeschlagener
  // Vollbild-Versuch darf ihn nicht über ein spätes fullscreenchange wieder
  // abschalten.
  let fallbackFullscreen = false;
  let fullscreenWanted = false;

  function fullscreenActive() {
    return document.fullscreenElement === root || root.classList.contains('pong-fs');
  }

  function syncFullButton() {
    if (!fullBtn) return;
    const active = fullscreenActive();
    fullBtn.textContent = active ? '🗗 Vollbild beenden' : '⛶ Vollbild';
    fullBtn.setAttribute('aria-pressed', active ? 'true' : 'false');
  }

  function applyFullscreenShell(active) {
    root.classList.toggle('pong-fs', active);
    document.documentElement.classList.toggle('pong-fs-open', active);
    syncFullButton();
    if (active) {
      layoutFullscreen();
      window.requestAnimationFrame(layoutFullscreen);
    } else {
      root.style.removeProperty('--pong-stage-width');
      window.requestAnimationFrame(fitCanvas);
      setTimeout(fitCanvas, 120);
    }
  }

  function leaveNativeFullscreen() {
    if (!document.fullscreenElement) return;
    try {
      const done = document.exitFullscreen();
      if (done && done.catch) done.catch(function () {});
    } catch (e) { /* egal */ }
  }

  function enterFullscreen() {
    // Sofort den festen Modus zeigen. Er hängt nicht von der Vollbild-Freigabe
    // ab und bleibt aktiv, wenn der Browser sie verweigert oder nicht antwortet.
    fullscreenWanted = true;
    fallbackFullscreen = true;
    applyFullscreenShell(true);
    if (document.fullscreenEnabled && root.requestFullscreen) {
      try {
        const done = root.requestFullscreen();
        if (done && done.then) {
          done.then(function () {
            if (fullscreenWanted) {
              // Echtes Vollbild aktiv: Beim Beenden räumt fullscreenchange auf.
              fallbackFullscreen = false;
              applyFullscreenShell(true);
            } else {
              // Der Nutzer hat schon beendet: spätes Vollbild sofort schließen.
              leaveNativeFullscreen();
            }
          }).catch(function () {});
        }
      } catch (e) { /* fester Modus bleibt */ }
    }
  }

  function exitFullscreen() {
    fullscreenWanted = false;
    fallbackFullscreen = false;
    leaveNativeFullscreen();
    applyFullscreenShell(false);
  }

  if (fullBtn) {
    fullBtn.hidden = false;
    fullBtn.addEventListener('click', function () {
      if (fullscreenActive()) exitFullscreen();
      else enterFullscreen();
    });
  }

  document.addEventListener('fullscreenchange', function () {
    if (document.fullscreenElement === root) {
      if (!fullscreenWanted) {
        // Spätes echtes Vollbild nach dem Beenden nicht wieder öffnen.
        leaveNativeFullscreen();
        return;
      }
      fallbackFullscreen = false;
      applyFullscreenShell(true);
    } else if (!fallbackFullscreen) {
      // Browser-Vollbild per Esc beendet; die Shell wird wieder normal.
      fullscreenWanted = false;
      applyFullscreenShell(false);
    }
  });

  // ---------------------------------------------------------------- Events

  if (startBtn) startBtn.addEventListener('click', startRun);
  if (pauseBtn) {
    pauseBtn.addEventListener('click', function () {
      if (S.phase === 'running') setPaused(true);
      else if (S.phase === 'paused') setPaused(false);
    });
  }
  if (restartBtn) restartBtn.addEventListener('click', restartRun);
  if (finishBtn) finishBtn.addEventListener('click', function () { endRun('manual'); });

  const resumeBtn = $('pong-resume');
  if (resumeBtn) resumeBtn.addEventListener('click', function () { setPaused(false); });
  const pauseRestartBtn = $('pong-pause-restart');
  if (pauseRestartBtn) pauseRestartBtn.addEventListener('click', restartRun);
  if (pauseEndBtn) pauseEndBtn.addEventListener('click', function () { endRun('manual'); });

  if (controlInputs.length) {
    root.addEventListener('change', function (ev) {
      const input = ev.target;
      if (!input || input.name !== 'pong-control') return;
      if (CONTROL_MODES.indexOf(input.value) === -1) return;
      S.controlMode = input.value;
      storeControls();
      applyControls();
      refreshUi();
    });
  }

  if (diffGroup) {
    diffGroup.addEventListener('click', function (ev) {
      const btn = ev.target.closest('.diff-btn');
      if (!btn) return;
      if (btn.tagName === 'A') {
        if (S.daily || S.phase !== 'idle') ev.preventDefault();
        return;
      }
      if (btn.disabled || S.daily || S.phase !== 'idle') return;
      const key = btn.getAttribute('data-diff');
      if (!key || !DIFF_LABELS[key]) return;
      S.difficulty = key;
      S.cfg = Engine.config(key, S.mode, S.daily);
      resetRound();
      refreshUi();
      draw();
    });
  }

  function onTabClick(view) {
    if (S.phase === 'starting') {
      P.toast('Die Runde startet gerade – bitte kurz warten.', 'info');
      return;
    }
    setView(view);
  }
  if (tabBot) tabBot.addEventListener('click', function () { onTabClick('bot'); });
  if (tabPlayers) tabPlayers.addEventListener('click', function () { onTabClick('players'); });
  if (vsBackBtn) vsBackBtn.addEventListener('click', function () { setView('bot'); });

  let resizeTimer = 0;
  window.addEventListener('resize', function () {
    layoutFullscreen();
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(function () { layoutFullscreen(); fitCanvas(); }, 80);
  });
  if (document.fonts && document.fonts.ready) {
    document.fonts.ready.then(function () { layoutFullscreen(); fitCanvas(); }).catch(function () {});
  }

  // ---------------------------------------------------------------- E2E-Hook

  function e2eApplyInputs(inputs, endTick) {
    const list = Array.isArray(inputs) ? inputs : [];
    resetRound();
    let li = 0;
    let ticks = 0;
    const limit = Math.max(1, Math.min(Number(endTick) || 1, Number(S.cfg.max_ticks) || 864000));
    while (ticks < limit && !S.state.done) {
      while (li < list.length && Number(list[li].tick) === ticks) {
        S.state.left_target = Engine.clampPaddle(Number(list[li].y));
        li++;
      }
      Engine.step(S.state, S.rng, S.cfg, S.mode);
      ticks++;
    }
    S.inputs = list.map(function (inp) {
      return { tick: Math.trunc(Number(inp.tick) || 0), y: Math.trunc(Number(inp.y) || 0) };
    });
    S.ticks = ticks;
    S.target = S.state.left_target;
    S.lastRecordedTarget = S.state.left_target;
    return ticks;
  }

  function e2eAutopilotRun(strategy, options) {
    const opts = Object.assign({}, options || {});
    if (S.cfg.end_at_target) opts.end_at_target = true;
    return Engine.autopilotRun(S.seed, S.difficulty, strategy === 'lose' ? 'lose' : 'win', opts);
  }

  function e2eAutopilotFinish(strategy, options) {
    if (S.phase !== 'running' && S.phase !== 'paused') return false;
    const run = e2eAutopilotRun(strategy, options);
    e2eApplyInputs(run.inputs, run.end_tick);
    S.endReason = S.cfg.end_at_target ? 'natural' : 'manual';
    S.phase = 'over';
    S.acc = 0;
    S.last = 0;
    refreshUi();
    draw();
    finishRun();
    return true;
  }

  /** E2E: Autopilot-Züge in die laufende Runde übernehmen, ohne sie zu beenden. */
  function e2eAutopilotPlay(strategy, options) {
    if (S.phase !== 'running' && S.phase !== 'paused') return false;
    const run = e2eAutopilotRun(strategy, options);
    const ticks = e2eApplyInputs(run.inputs, run.end_tick);
    S.acc = 0;
    S.last = 0;
    refreshUi();
    draw();
    return {
      ticks: ticks,
      scoreLeft: S.state.score_left,
      scoreRight: S.state.score_right,
      winAchieved: !!S.state.win_achieved,
      eliteAchieved: !!S.state.elite_achieved,
    };
  }

  /** E2E: beliebige gültige Eingaben in die laufende Runde übernehmen (z. B. für keepalive-Tests). */
  function e2eLoadInputs(inputs, endTick) {
    if (S.phase !== 'running' && S.phase !== 'paused') return false;
    const ticks = e2eApplyInputs(inputs, endTick);
    S.acc = 0;
    S.last = 0;
    refreshUi();
    draw();
    return ticks;
  }

  function e2eSetPauseTimeout(ms) {
    const value = Math.max(100, Number(ms) || PAUSE_TIMEOUT_MS);
    S.pauseTimeoutMs = value;
    if (S.phase === 'paused' && S.pausedAt) {
      S.pausedAt = Date.now();
      updatePauseCountdown();
      schedulePauseTimeout();
    }
    return value;
  }

  if (root.getAttribute('data-e2e') === '1' && params.get('e2e') === '1') {
    window.__pongE2E = {
      state: function () {
        const s = S.state || {};
        return {
          phase: S.phase,
          difficulty: S.difficulty,
          daily: S.daily,
          seed: S.seed,
          token: S.token,
          ticks: S.ticks,
          inputs: S.inputs.length,
          scoreLeft: s.score_left || 0,
          scoreRight: s.score_right || 0,
          leftY: s.left_y || 0,
          rightY: s.right_y || 0,
          ballX: s.ball_x || 0,
          ballY: s.ball_y || 0,
          target: S.target,
          view: S.view,
          winAchieved: !!s.win_achieved,
          eliteAchieved: !!s.elite_achieved,
          done: !!s.done,
          winner: s.winner || null,
          controlMode: S.controlMode,
          endReason: S.endReason,
          endAtTarget: !!S.cfg.end_at_target,
          pauseTimeoutMs: S.pauseTimeoutMs,
          pauseCountdown: pauseCountdown ? pauseCountdown.textContent.trim() : '',
          pauseCountdownHidden: !!(pauseCountdown && pauseCountdown.hidden),
          bossTarget: S.bossTarget,
          bossEliteRequired: S.bossEliteRequired,
          modeBotHidden: !!(modeBot && modeBot.hidden),
          modePlayersHidden: !!(modePlayers && modePlayers.hidden),
          startDisabled: !!(startBtn && startBtn.disabled),
          finishHidden: !!(finishBtn && finishBtn.hidden),
          finishDisabled: !!(finishBtn && finishBtn.disabled),
          pauseHidden: !!(pauseOverlay && pauseOverlay.hidden),
          resultOpen: !!(Result && typeof Result.isOpen === 'function' && Result.isOpen()),
        };
      },
      autopilotFinish: e2eAutopilotFinish,
      autopilotPlay: e2eAutopilotPlay,
      loadInputs: e2eLoadInputs,
      setPauseTimeout: e2eSetPauseTimeout,
      endRun: function () { endRun('manual'); return true; },
    };
  }

  // ---------------------------------------------------------------- Init

  loadControls();
  S.cfg = Engine.config(S.difficulty, S.mode, S.daily);
  S.seed = 0;
  resetRound();
  fitCanvas();
  refreshUi();
  applyControls();
  setView('bot');
  if (S.daily) loadDailyMeta();
  else hideDailyBanner();
  window.requestAnimationFrame(loop);
})();
