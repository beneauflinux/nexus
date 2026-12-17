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
  const DIFF_LABELS = { easy: 'Leicht', medium: 'Mittel', hard: 'Schwer', boss: 'Boss' };
  const MODES = ['ai', 'local', 'online'];

  const stage = $('pong-stage');
  const resultMount = stage;
  const canvas = $('pong-canvas');
  if (!stage || !canvas) return;
  const ctx = canvas.getContext('2d');
  if (!ctx) return;

  const pauseOverlay = $('pong-pause-overlay');
  const startBtn = $('pong-start');
  const pauseBtn = $('pong-pause');
  const restartBtn = $('pong-restart');
  const fullBtn = $('pong-full');
  const fsExitBtn = $('pong-fs-exit');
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

  const params = new URLSearchParams(window.location.search);
  const bossOwned = root.getAttribute('data-boss-owned') === '1';
  const bossTarget = Math.max(0, parseInt(root.getAttribute('data-boss-target') || '11', 10) || 11);
  const bossEliteRequired = Math.max(0, parseInt(root.getAttribute('data-boss-elite') || '1', 10) || 1);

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
    bests: Object.assign({ easy: 0, medium: 0, hard: 0, boss: 0 }, serverBests),
    bossTarget: bossTarget,
    bossEliteRequired: bossEliteRequired,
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

  // ---------------------------------------------------------------- Zustand

  function resetRound() {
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
        : 'Gegen Bot · Ziel ' + targetFor(S.difficulty) + ' Punkte';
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
        S.cfg = Engine.config(S.difficulty, S.mode);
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
    let cfg = Engine.config(S.difficulty, S.mode);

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
          if (Number(cfg.boss_elite) > 0) S.bossEliteRequired = Number(cfg.boss_elite);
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
      cfg = Engine.config(S.difficulty, S.mode);
      S.daily = false;
    }

    S.cfg = cfg;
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
    if (paused && S.phase === 'running') {
      S.phase = 'paused';
      S.acc = 0;
      S.last = 0;
      S.keys.up = false;
      S.keys.down = false;
      S.pointerActive = false;
      S.pointerId = null;
      showPauseOverlay();
    } else if (!paused && S.phase === 'paused') {
      S.phase = 'running';
      S.acc = 0;
      S.last = 0;
      hidePauseOverlay();
      focusCanvas();
    } else {
      return;
    }
    refreshUi();
    draw();
  }

  function toIdle() {
    if (S.phase === 'running' || S.phase === 'starting') return;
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

    const elapsed = (Date.now() - S.startedAt) / 1000;
    const won = S.state.winner === 'left';
    let awarded = null;
    let note = '';

    if (P.isGuest) {
      note = 'Gastmodus – Punkte, Bestwerte und Rangliste werden nicht gespeichert.';
      updateHud();
    } else if (!S.token) {
      note = 'Diese Runde lief ohne Serverprüfung – keine Punkte.';
    } else if (elapsed < MIN_SCORED_SECONDS) {
      note = 'Runde unter ' + MIN_SCORED_SECONDS + ' Sekunden – nicht gewertet.';
    } else {
      awarded = await P.submitResult(S.token, { inputs: S.inputs });
      S.token = null;
      if (awarded) applyBests(awarded.bests);
      else note = 'Die Wertung konnte nicht gespeichert werden.';
    }

    if (S.phase !== 'over') return;
    showResult(awarded, note);
  }

  function showResult(awarded, note) {
    if (!Result || typeof Result.show !== 'function') return;
    const s = S.state;
    const boss = S.difficulty === 'boss';
    const names = sideNames();
    const won = awarded && typeof awarded.won === 'boolean' ? awarded.won : s.winner === 'left';
    // Der Server liefert die geprüften Flags (Bit 2 = Boss-Sieg ohne Gegentor).
    const flags = awarded && awarded.flags !== undefined && awarded.flags !== null
      ? Number(awarded.flags) || 0
      : (Number(s.flags) || 0);
    const bossEliteWon = boss && won && ((flags & 2) !== 0 || (awarded && awarded.flags === undefined && s.score_right === 0));
    const durationSeconds = awarded && Number.isFinite(Number(awarded.elapsed))
      ? Number(awarded.elapsed)
      : S.ticks / 120;
    const title = S.daily
      ? 'Tages-Challenge beendet'
      : (boss
        ? (won ? (bossEliteWon ? 'Boss-Meister' : 'Boss bezwungen') : 'Boss-Runde beendet')
        : (won ? 'Sieg' : 'Niederlage'));
    const tone = boss ? (won ? 'win' : 'neutral') : (won ? 'win' : 'loss');

    const stats = [
      { label: names.left, value: s.score_left },
      { label: names.right, value: s.score_right },
      { label: 'Längste Rallye', value: s.max_rally },
      { label: 'Schlägertreffer', value: s.hits },
      { label: 'Dauer', value: formatDuration(durationSeconds) },
    ];
    if (boss) {
      stats.push({ label: 'Boss-Ziel', value: S.bossTarget });
      stats.push({ label: 'Meister ohne Gegentor', value: bossEliteWon ? 'Ja' : '–' });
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
      quickStart: !S.daily && (P.isGuest || !!awarded),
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

    if (!S.pointerActive) {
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

    if (S.state.done) {
      S.phase = 'over';
      S.acc = 0;
      S.last = 0;
      refreshUi();
      draw();
      finishRun();
      return;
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
    }
  });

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
    if (!S.pointerActive || ev.pointerId !== S.pointerId) return;
    if (S.phase !== 'running') return;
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

  let fallbackFullscreen = false;
  let fullscreenWanted = false;

  function fullscreenActive() {
    return document.fullscreenElement === stage || stage.classList.contains('pong-fs');
  }

  function syncFullButton() {
    if (!fullBtn) return;
    const active = fullscreenActive();
    fullBtn.textContent = active ? '🗗 Vollbild beenden' : '⛶ Vollbild';
    fullBtn.setAttribute('aria-pressed', active ? 'true' : 'false');
  }

  function applyFullscreenShell(active) {
    stage.classList.toggle('pong-fs', active);
    document.documentElement.classList.toggle('pong-fs-open', active);
    syncFullButton();
    window.requestAnimationFrame(fitCanvas);
  }

  function leaveNativeFullscreen() {
    if (!document.fullscreenElement) return;
    try {
      const done = document.exitFullscreen();
      if (done && done.catch) done.catch(function () {});
    } catch (e) { /* egal */ }
  }

  function enterFullscreen() {
    fullscreenWanted = true;
    fallbackFullscreen = true;
    applyFullscreenShell(true);
    if (document.fullscreenEnabled && stage.requestFullscreen) {
      try {
        const done = stage.requestFullscreen();
        if (done && done.then) {
          done.then(function () {
            if (fullscreenWanted) {
              fallbackFullscreen = false;
              applyFullscreenShell(true);
            } else {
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
  if (fsExitBtn) fsExitBtn.addEventListener('click', exitFullscreen);

  document.addEventListener('fullscreenchange', function () {
    if (document.fullscreenElement === stage) {
      if (!fullscreenWanted) {
        leaveNativeFullscreen();
        return;
      }
      fallbackFullscreen = false;
      applyFullscreenShell(true);
    } else if (!fallbackFullscreen) {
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

  const resumeBtn = $('pong-resume');
  if (resumeBtn) resumeBtn.addEventListener('click', function () { setPaused(false); });
  const pauseRestartBtn = $('pong-pause-restart');
  if (pauseRestartBtn) pauseRestartBtn.addEventListener('click', restartRun);
  const pauseEndBtn = $('pong-pause-menu');
  if (pauseEndBtn) pauseEndBtn.addEventListener('click', toIdle);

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
      S.cfg = Engine.config(key, S.mode);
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

  window.addEventListener('resize', fitCanvas);
  if (document.fonts && document.fonts.ready) {
    document.fonts.ready.then(fitCanvas).catch(function () {});
  }

  // ---------------------------------------------------------------- E2E-Hook

  function e2eAutopilotFinish(strategy) {
    if (S.phase !== 'running' && S.phase !== 'paused') return false;
    const inputs = Engine.autopilotInputs(S.seed, S.difficulty, strategy === 'lose' ? 'lose' : 'win');
    resetRound();
    let li = 0;
    let ticks = 0;
    while (!S.state.done && ticks < S.cfg.max_ticks) {
      while (li < inputs.length && inputs[li].tick === ticks) {
        S.state.left_target = Engine.clampPaddle(inputs[li].y);
        li++;
      }
      Engine.step(S.state, S.rng, S.cfg, S.mode);
      ticks++;
    }
    S.inputs = inputs;
    S.ticks = ticks;
    S.target = S.state.left_target;
    S.lastRecordedTarget = S.state.left_target;
    S.phase = 'over';
    S.acc = 0;
    S.last = 0;
    refreshUi();
    draw();
    finishRun();
    return true;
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
          modeBotHidden: !!(modeBot && modeBot.hidden),
          modePlayersHidden: !!(modePlayers && modePlayers.hidden),
          startDisabled: !!(startBtn && startBtn.disabled),
          pauseHidden: !!(pauseOverlay && pauseOverlay.hidden),
          resultOpen: !!(Result && typeof Result.isOpen === 'function' && Result.isOpen()),
        };
      },
      autopilotFinish: e2eAutopilotFinish,
    };
  }

  // ---------------------------------------------------------------- Init

  S.cfg = Engine.config(S.difficulty, S.mode);
  S.seed = 0;
  resetRound();
  fitCanvas();
  refreshUi();
  setView('bot');
  if (S.daily) loadDailyMeta();
  else hideDailyBanner();
  window.requestAnimationFrame(loop);
})();
