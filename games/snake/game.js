/**
 * NEXUS Arcade – Snake
 * ============================================================
 * Gitter-Schlange mit Futter, drei Stufen und Boss-Hindernissen.
 *
 * Die Simulation ist bit-identisch zu snake_replay() in includes/snake.php:
 * feste Ticks, Ganzzahl-Gitter und dieselbe mulberry32-Reihe. Der Server
 * spielt die Runde aus Seed und Richtungswechseln nach und vergibt die Punkte.
 *
 * Vanilla JS · nutzt window.Platform für Session, Punkte & Bestwert.
 */
(function () {
  'use strict';

  const root = document.querySelector('.gp-snake');
  if (!root) return;

  const P = window.Platform || {
    isGuest: true,
    post: async function () { return { ok: false }; },
    get: async function () { return null; },
    submitResult: async function () { return null; },
    toast: function () {},
    url: function (path) { return '/' + path; },
  };
  const $ = function (id) { return document.getElementById(id); };
  const Result = window.GameResult;
  const resultMount = root.querySelector('.snake-stage');
  const canvas = $('snake-canvas');
  if (!canvas) return;
  const ctx = canvas.getContext('2d');
  if (!ctx) return;

  const LS_BEST_PREFIX = 'nexus_snake_best_';
  const MIN_SCORED_SECONDS = 3;
  const DIFF_LABELS = { easy: 'Leicht', medium: 'Mittel', hard: 'Schwer', boss: 'Boss' };
  const DELTA = {
    up: [0, -1], down: [0, 1], left: [-1, 0], right: [1, 0],
  };

  const serverBests = (function () {
    try {
      const parsed = JSON.parse(root.getAttribute('data-bests') || '{}');
      return parsed && typeof parsed === 'object' ? parsed : {};
    } catch (e) { return {}; }
  })();
  const BOSS_TARGET = Math.max(0, parseInt(root.getAttribute('data-boss-target') || '0', 10) || 0);
  const BOSS_ELITE = Math.max(0, parseInt(root.getAttribute('data-boss-elite') || '0', 10) || 0);

  const FALLBACK = {
    cols: 18, rows: 26,
    start_x: 9, start_y: 13, start_len: 3, start_dir: 'right',
    tps: 8, max_ticks: 18000, max_moves: 5000,
    obstacles: [], boss_target: 0, boss_elite: 0,
  };

  const S = {
    difficulty: 'medium',
    daily: false,
    cfg: FALLBACK,
    seed: 0,
    rng: null,
    token: null,
    phase: 'idle',        // idle | starting | running | paused | over
    body: [],             // Kopf zuerst, Schwanz zuletzt
    dir: 'right',
    queue: [],
    food: null,
    obstacles: {},
    score: 0,
    ticks: 0,
    moves: [],
    best: 0,
    bossTarget: BOSS_TARGET,
    bossElite: BOSS_ELITE,
    filled: false,
    limit: false,
    startedAt: 0,
    acc: 0, last: 0,
    dpr: 1,
    pointerStart: null,
  };

  function bestKey() { return LS_BEST_PREFIX + S.difficulty; }

  function loadBest() {
    if (!P.isGuest) {
      S.best = Math.max(0, parseInt(serverBests[S.difficulty] || '0', 10) || 0);
      return;
    }
    try { S.best = parseInt(localStorage.getItem(bestKey()) || '0', 10) || 0; }
    catch (e) { S.best = 0; /* gesperrt */ }
  }

  function applyBests(bests) {
    if (!bests || typeof bests !== 'object') return;
    ['easy', 'medium', 'hard', 'boss'].forEach(function (difficulty) {
      const value = parseInt(bests[difficulty], 10);
      if (Number.isFinite(value) && value >= 0) serverBests[difficulty] = value;
    });
    loadBest();
    updateHud();
  }

  loadBest();

  // ---------------------------------------------------------------- RNG

  /** mulberry32 – MUSS bit-identisch zu rng2048_next() in PHP sein. */
  function createRng(state) {
    let a = state | 0;
    return function () {
      a = (a + 0x6D2B79F5) | 0;
      let t = Math.imul(a ^ (a >>> 15), 1 | a);
      t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
      return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
  }

  function opposite(dir) {
    return { up: 'down', down: 'up', left: 'right', right: 'left' }[dir] || '';
  }

  function obstacleMap() {
    const map = {};
    const list = Array.isArray(S.cfg.obstacles) ? S.cfg.obstacles : [];
    list.forEach(function (cell) {
      if (Array.isArray(cell) && cell.length >= 2) map[cell[0] + ',' + cell[1]] = true;
    });
    return map;
  }

  /** Futter auf eine freie Zelle legen – gleiche Reihenfolge wie im Replay. */
  function spawnFood() {
    const blocked = Object.assign({}, S.obstacles);
    S.body.forEach(function (seg) { blocked[seg[0] + ',' + seg[1]] = true; });

    const free = [];
    for (let y = 0; y < S.cfg.rows; y++) {
      for (let x = 0; x < S.cfg.cols; x++) {
        if (!blocked[x + ',' + y]) free.push([x, y]);
      }
    }
    if (!free.length) return null;

    let index = Math.floor(S.rng() * free.length);
    if (!Number.isFinite(index) || index < 0) index = 0;
    if (index >= free.length) index = free.length - 1;
    return free[index];
  }

  function resetRun() {
    S.obstacles = obstacleMap();
    S.body = [];
    const startLen = Math.max(1, parseInt(S.cfg.start_len, 10) || 3);
    for (let i = 0; i < startLen; i++) {
      S.body.push([(parseInt(S.cfg.start_x, 10) || 9) - i, parseInt(S.cfg.start_y, 10) || 13]);
    }
    S.dir = S.cfg.start_dir === 'up' || S.cfg.start_dir === 'down'
      || S.cfg.start_dir === 'left' || S.cfg.start_dir === 'right'
      ? S.cfg.start_dir : 'right';
    S.queue = [];
    S.score = 0;
    S.ticks = 0;
    S.moves = [];
    S.filled = false;
    S.limit = false;
    S.rng = createRng(S.seed | 0);
    S.food = spawnFood();
    updateHud();
    draw();
  }

  function updateHud() {
    const score = $('snake-score');
    const length = $('snake-length');
    const best = $('snake-best');
    const label = $('snake-best-label');
    if (score) score.textContent = String(S.score);
    if (length) length.textContent = String(S.body.length);
    if (best) best.textContent = String(S.best);
    if (label) label.textContent = 'Bestwert · ' + (DIFF_LABELS[S.difficulty] || 'Mittel');

    const bossLine = $('snake-boss');
    if (bossLine) bossLine.hidden = S.difficulty !== 'boss';
    const bossGoal = $('snake-boss-goal');
    if (bossGoal) bossGoal.hidden = S.difficulty !== 'boss';

    const bossCount = $('snake-boss-count');
    const bossFill = $('snake-boss-fill');
    const bossGoalValue = $('snake-boss-goal-value');
    if (bossCount) bossCount.textContent = String(S.score);
    if (bossGoalValue) bossGoalValue.textContent = String(S.bossTarget || 20);
    if (bossFill) {
      const pct = S.bossTarget > 0 ? Math.min(100, (S.score / S.bossTarget) * 100) : 0;
      bossFill.style.width = pct.toFixed(1) + '%';
    }
  }

  // ---------------------------------------------------------------- Stufe

  function syncDiffButtons() {
    const group = $('snake-diff');
    if (!group) return;
    const locked = S.daily || S.phase !== 'idle';
    group.querySelectorAll('.diff-btn').forEach(function (b) {
      const on = b.getAttribute('data-diff') === S.difficulty;
      b.classList.toggle('active', on);
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
      b.disabled = locked;
      if (b.tagName === 'A') {
        b.style.pointerEvents = locked ? 'none' : '';
        b.setAttribute('aria-disabled', locked ? 'true' : 'false');
        if (locked) b.setAttribute('tabindex', '-1'); else b.removeAttribute('tabindex');
      }
    });
    const goal = $('snake-boss-goal');
    if (goal) goal.hidden = S.difficulty !== 'boss';
  }

  function updatePauseButton() {
    const btn = $('snake-pause');
    if (!btn) return;
    const active = S.phase === 'running' || S.phase === 'paused';
    btn.disabled = !active;
    btn.textContent = S.phase === 'paused' ? 'Weiter' : 'Pause';
    btn.setAttribute('aria-pressed', S.phase === 'paused' ? 'true' : 'false');
  }

  // ---------------------------------------------------------------- Start & Ende

  async function startRun() {
    if (S.phase !== 'idle') return;

    S.phase = 'starting';
    $('snake-start').disabled = true;
    syncDiffButtons();
    updatePauseButton();

    let token = null;
    let seed = 0;
    let cfg = FALLBACK;

    if (!P.isGuest) {
      try {
        const res = await P.post('/snake-start.php', { difficulty: S.difficulty, daily: S.daily });
        if (res && res.ok && res.token) {
          token = res.token;
          seed = res.seed >>> 0;
          if (res.config) cfg = res.config;
          if (res.difficulty) S.difficulty = res.difficulty;
          S.daily = !!res.daily;
          if (res.config && Number(res.config.boss_target) > 0) S.bossTarget = Number(res.config.boss_target);
          if (res.config && Number(res.config.boss_elite) > 0) S.bossElite = Number(res.config.boss_elite);
          applyBests(res.bests);
          if (S.daily) loadDailyMeta(); else hideDailyBanner();
        } else if (res && res.error) {
          S.phase = 'idle';
          $('snake-start').disabled = false;
          syncDiffButtons();
          updatePauseButton();
          if (S.daily) showDailyNotice(res.error); else P.toast(res.error, 'error');
          return;
        }
      } catch (e) { /* ohne Session weiterspielen */ }
    }

    if (!token && S.difficulty === 'boss') {
      S.phase = 'idle';
      $('snake-start').disabled = false;
      syncDiffButtons();
      updatePauseButton();
      P.toast('Der Boss-Modus braucht eine angemeldete, freigeschaltete Runde.', 'error');
      return;
    }
    if (!token) seed = (Math.random() * 4294967296) >>> 0;

    S.cfg = cfg;
    S.seed = seed;
    S.token = token;
    S.phase = 'running';
    S.startedAt = Date.now();
    S.acc = 0;
    S.last = 0;

    resetRun();
    fitCanvas();
    syncDiffButtons();
    updatePauseButton();
    updateHud();
  }

  function die() {
    if (S.phase !== 'running') return;
    S.phase = 'over';
    syncDiffButtons();
    updatePauseButton();
    draw();
    finishRun();
  }

  async function finishRun() {
    const elapsed = (Date.now() - S.startedAt) / 1000;
    let awarded = null;
    let note = '';

    if (P.isGuest) {
      note = Result.guestNote({ localBest: true });
      if (S.score > S.best) {
        S.best = S.score;
        try { localStorage.setItem(bestKey(), String(S.best)); } catch (e) { /* gesperrt */ }
      }
      updateHud();
    } else if (!S.token) {
      note = 'Diese Runde lief ohne Serverprüfung – keine Punkte.';
    } else if (elapsed < MIN_SCORED_SECONDS) {
      note = 'Runde unter ' + MIN_SCORED_SECONDS + ' Sekunden – nicht gewertet.';
    } else {
      awarded = await P.submitResult(S.token, { moves: S.moves });
      S.token = null;
      if (awarded) applyBests(awarded.bests);
      else note = 'Die Wertung konnte nicht gespeichert werden.';
    }

    showResult(awarded, note);
  }

  function showResult(awarded, note) {
    const boss = S.difficulty === 'boss';
    const bossWon = boss && (!!(awarded && awarded.won) || (S.bossTarget > 0 && S.score >= S.bossTarget));
    const won = boss ? bossWon : (S.score >= 10 || !!(awarded && awarded.won));
    const title = S.daily
      ? 'Tages-Challenge beendet'
      : (boss
        ? (bossWon
          ? (S.bossElite > 0 && S.score >= S.bossElite ? 'Boss-Meister' : 'Boss bezwungen')
          : 'Boss-Runde beendet')
        : 'Runde beendet');

    const actions = [];
    if (!S.daily) actions.push({ label: 'Neue Runde', variant: 'primary', onClick: toIdle });

    Result.show({
      mount: resultMount,
      gameKey: 'snake',
      difficulty: S.difficulty,
      daily: S.daily,
      dailyRank: true,
      tone: boss ? (bossWon ? 'win' : 'neutral') : (won ? 'win' : 'loss'),
      title: title,
      subtitle: 'Futter: ' + S.score + (S.limit ? ' · Rundenlimit' : '') + (S.filled ? ' · Feld voll' : ''),
      stats: [
        { label: 'Futter', value: S.score },
        { label: 'Länge', value: S.body.length },
        ...(boss ? [
          { label: 'Boss-Ziel', value: S.bossTarget },
          { label: 'Meister ab', value: S.bossElite },
        ] : []),
        { label: 'Bestwert · ' + (DIFF_LABELS[S.difficulty] || 'Mittel'), value: S.best },
      ],
      rewardHtml: Result.rewardHtml(awarded),
      note: note,
      actions: actions,
      // Nach dem X zurück ins Startmenü: Stufe wählen und neue Runde starten.
      onClose: function () { S.daily = false; toIdle(); },
    });
  }

  function toIdle() {
    if (S.phase === 'running' || S.phase === 'starting') return;
    S.phase = 'idle';
    S.token = null;
    Result.hide();
    $('snake-start').disabled = false;
    resetRun();
    syncDiffButtons();
    updatePauseButton();
    hideDailyBanner();
    draw();
  }

  function showDailyNotice(message) {
    Result.show({
      mount: resultMount,
      gameKey: 'snake',
      difficulty: S.difficulty,
      daily: true,
      tone: 'neutral',
      kicker: 'Tages-Challenge',
      title: 'Tages-Challenge',
      subtitle: 'Heute für alle dieselbe Schlange · ein Versuch pro Tag',
      note: message || 'Dein heutiger Versuch ist bereits gewertet.',
      actions: [{
        label: 'Normale Runde',
        onClick: function () { S.daily = false; toIdle(); },
      }],
      onClose: function () { S.daily = false; toIdle(); },
    });
  }

  async function loadDailyMeta() {
    if (P.isGuest || !P.get) return null;
    let res = null;
    try {
      res = await P.get('/daily.php?game_key=snake');
    } catch (e) {
      return null;
    }
    if (!res || !res.ok) return null;

    const banner = $('snake-daily-banner');
    if (banner) banner.hidden = !S.daily;
    const streak = $('snake-daily-streak');
    if (streak) streak.textContent = String((res.streak && res.streak.current) || 0);
    const cd = $('snake-daily-countdown');
    if (cd && Number.isFinite(Number(res.ends_in))) {
      cd.setAttribute('data-ends-in', String(res.ends_in));
    }
    return res.games && res.games[0] ? res.games[0] : null;
  }

  function hideDailyBanner() {
    const banner = $('snake-daily-banner');
    if (banner) banner.hidden = true;
  }

  // ---------------------------------------------------------------- Tick

  function turn(dir) {
    if (S.phase !== 'running') return;
    const last = S.queue.length ? S.queue[S.queue.length - 1] : S.dir;
    if (dir === last || dir === opposite(last)) return;
    // Höchstens zwei Wendungen vorausdenken. Weitere Eingaben verfallen,
    // damit die aufgezeichnete Reihenfolge nie eine verbotene Wendung enthält.
    if (S.queue.length >= 2) return;
    S.queue.push(dir);
  }

  function tickOnce() {
    if (S.phase !== 'running') return;

    S.ticks++;
    if (S.queue.length) {
      const next = S.queue.shift();
      if (next !== S.dir && next !== opposite(S.dir)) {
        S.dir = next;
        S.moves.push({ tick: S.ticks, dir: next });
      }
    }

    const d = DELTA[S.dir];
    const nx = S.body[0][0] + d[0];
    const ny = S.body[0][1] + d[1];

    if (nx < 0 || nx >= S.cfg.cols || ny < 0 || ny >= S.cfg.rows
        || S.obstacles[nx + ',' + ny]) {
      die();
      return;
    }

    const eat = S.food && nx === S.food[0] && ny === S.food[1];
    const check = eat ? S.body : S.body.slice(0, -1);
    if (check.some(function (seg) { return seg[0] === nx && seg[1] === ny; })) {
      die();
      return;
    }

    S.body.unshift([nx, ny]);
    if (eat) {
      S.score++;
      S.food = spawnFood();
      if (!S.food) {
        S.filled = true;
        S.phase = 'over';
        syncDiffButtons();
        updatePauseButton();
        draw();
        finishRun();
        return;
      }
    } else {
      S.body.pop();
    }

    if (S.ticks >= (S.cfg.max_ticks || 18000)) {
      S.limit = true;
      S.phase = 'over';
      syncDiffButtons();
      updatePauseButton();
      draw();
      finishRun();
      return;
    }

    updateHud();
    draw();
  }

  function setPaused(paused) {
    if (paused && S.phase === 'running') {
      S.phase = 'paused';
      S.acc = 0;
      S.last = 0;
    } else if (!paused && S.phase === 'paused') {
      S.phase = 'running';
      S.acc = 0;
      S.last = 0;
    } else {
      return;
    }
    syncDiffButtons();
    updatePauseButton();
    draw();
  }

  // ---------------------------------------------------------------- Rendering

  const stage = root.querySelector('.snake-stage');

  function fitCanvas() {
    const dpr = Math.min(2, window.devicePixelRatio || 1);
    const w = Math.round(canvas.clientWidth || 360);
    const h = Math.round(canvas.clientHeight || 520);
    S.dpr = dpr;
    canvas.width = Math.round(w * dpr);
    canvas.height = Math.round(h * dpr);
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

  function draw() {
    const dpr = S.dpr || 1;
    const W = canvas.width / dpr;
    const H = canvas.height / dpr;
    const cols = Math.max(1, parseInt(S.cfg.cols, 10) || 18);
    const rows = Math.max(1, parseInt(S.cfg.rows, 10) || 26);
    const cell = Math.min(W / cols, H / rows);
    const boardW = cell * cols;
    const boardH = cell * rows;
    const ox = (W - boardW) / 2;
    const oy = (H - boardH) / 2;

    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    ctx.clearRect(0, 0, W, H);

    const sky = ctx.createLinearGradient(0, 0, 0, H);
    sky.addColorStop(0, '#081426');
    sky.addColorStop(0.6, '#0b1f2c');
    sky.addColorStop(1, '#071a16');
    ctx.fillStyle = sky;
    ctx.fillRect(0, 0, W, H);

    // Spielfeld
    ctx.fillStyle = 'rgba(5, 24, 26, .82)';
    roundRect(ox - 2, oy - 2, boardW + 4, boardH + 4, 12);
    ctx.fill();

    ctx.strokeStyle = 'rgba(134, 239, 172, .085)';
    ctx.lineWidth = 1;
    for (let x = 1; x < cols; x++) {
      ctx.beginPath();
      ctx.moveTo(ox + x * cell, oy);
      ctx.lineTo(ox + x * cell, oy + boardH);
      ctx.stroke();
    }
    for (let y = 1; y < rows; y++) {
      ctx.beginPath();
      ctx.moveTo(ox, oy + y * cell);
      ctx.lineTo(ox + boardW, oy + y * cell);
      ctx.stroke();
    }

    // Hindernisse
    Object.keys(S.obstacles).forEach(function (key) {
      const parts = key.split(',');
      const x = parseInt(parts[0], 10);
      const y = parseInt(parts[1], 10);
      ctx.fillStyle = '#5b2434';
      roundRect(ox + x * cell + 1, oy + y * cell + 1, cell - 2, cell - 2, 3);
      ctx.fill();
      ctx.fillStyle = 'rgba(251, 113, 133, .25)';
      roundRect(ox + x * cell + 4, oy + y * cell + 4, Math.max(2, cell - 8), Math.max(2, cell - 8), 2);
      ctx.fill();
    });

    // Futter
    if (S.food) {
      const pulse = 0.5 + 0.5 * Math.sin(performance.now() / 180);
      const fx = ox + S.food[0] * cell + cell / 2;
      const fy = oy + S.food[1] * cell + cell / 2;
      ctx.save();
      ctx.shadowColor = 'rgba(251, 191, 36, .85)';
      ctx.shadowBlur = 8 + pulse * 7;
      ctx.fillStyle = '#fbbf24';
      ctx.beginPath();
      ctx.arc(fx, fy, cell * 0.29 + pulse * cell * 0.03, 0, Math.PI * 2);
      ctx.fill();
      ctx.restore();
      ctx.fillStyle = '#fef3c7';
      ctx.beginPath();
      ctx.arc(fx - cell * 0.08, fy - cell * 0.1, cell * 0.08, 0, Math.PI * 2);
      ctx.fill();
    }

    // Schlange vom Schwanz zum Kopf zeichnen
    for (let i = S.body.length - 1; i >= 0; i--) {
      const seg = S.body[i];
      const isHead = i === 0;
      ctx.fillStyle = isHead ? '#86efac' : (i % 2 ? '#34d399' : '#22c58b');
      roundRect(
        ox + seg[0] * cell + (isHead ? 1 : cell * 0.09),
        oy + seg[1] * cell + (isHead ? 1 : cell * 0.09),
        cell - (isHead ? 2 : cell * 0.18),
        cell - (isHead ? 2 : cell * 0.18),
        isHead ? cell * 0.34 : cell * 0.28
      );
      ctx.fill();
    }

    // Augen
    if (S.body.length) {
      const head = S.body[0];
      const hx = ox + head[0] * cell + cell / 2;
      const hy = oy + head[1] * cell + cell / 2;
      const off = cell * 0.19;
      const forward = DELTA[S.dir] || DELTA.right;
      const side = [-forward[1], forward[0]];
      [-1, 1].forEach(function (sign) {
        const ex = hx + side[0] * off * sign + forward[0] * cell * 0.12;
        const ey = hy + side[1] * off * sign + forward[1] * cell * 0.12;
        ctx.fillStyle = '#07130e';
        ctx.beginPath();
        ctx.arc(ex, ey, Math.max(1.3, cell * 0.075), 0, Math.PI * 2);
        ctx.fill();
      });
    }

    // Start-/Pause-Hinweis
    if (S.phase === 'idle' || S.phase === 'starting') {
      ctx.fillStyle = 'rgba(4, 12, 22, .64)';
      roundRect(W / 2 - Math.min(150, W / 2 - 10), H / 2 - 42, Math.min(300, W - 20), 84, 12);
      ctx.fill();
      ctx.fillStyle = '#ffffff';
      ctx.textAlign = 'center';
      ctx.font = '800 20px Manrope, Inter, sans-serif';
      ctx.fillText('Snake starten', W / 2, H / 2 - 4);
      ctx.fillStyle = 'rgba(255, 255, 255, .72)';
      ctx.font = '500 14px Inter, sans-serif';
      ctx.fillText('Pfeile · WASD · Wischen', W / 2, H / 2 + 22);
    } else if (S.phase === 'paused') {
      ctx.fillStyle = 'rgba(4, 12, 22, .7)';
      ctx.fillRect(0, 0, W, H);
      ctx.fillStyle = '#ffffff';
      ctx.textAlign = 'center';
      ctx.font = '800 26px Manrope, Inter, sans-serif';
      ctx.fillText('Pause', W / 2, H / 2 - 4);
      ctx.fillStyle = 'rgba(255, 255, 255, .72)';
      ctx.font = '500 14px Inter, sans-serif';
      ctx.fillText('Weiter mit dem Pause-Knopf', W / 2, H / 2 + 24);
    }
  }

  // ---------------------------------------------------------------- Loop

  function loop(now) {
    requestAnimationFrame(loop);
    if (S.phase === 'running') {
      if (!S.last) S.last = now;
      let dt = (now - S.last) / 1000;
      S.last = now;
      if (dt > 0.25) dt = 0.25;
      S.acc += dt;
      const step = 1 / Math.max(1, Number(S.cfg.tps) || 8);
      let guard = 0;
      while (S.acc >= step && S.phase === 'running' && guard++ < 8) {
        tickOnce();
        S.acc -= step;
      }
    } else {
      S.last = 0;
      S.acc = 0;
    }
    if (S.phase === 'idle' || S.phase === 'paused') draw();
  }

  // ---------------------------------------------------------------- Eingabe

  function pointerTurn(dx, dy) {
    if (Math.abs(dx) < 18 && Math.abs(dy) < 18) return;
    if (Math.abs(dx) > Math.abs(dy)) turn(dx > 0 ? 'right' : 'left');
    else turn(dy > 0 ? 'down' : 'up');
  }

  canvas.addEventListener('pointerdown', function (e) {
    e.preventDefault();
    if (S.phase === 'idle') {
      startRun();
      return;
    }
    if (S.phase !== 'running') return;
    S.pointerStart = { x: e.clientX, y: e.clientY };
  });

  canvas.addEventListener('pointerup', function (e) {
    if (!S.pointerStart) return;
    const dx = e.clientX - S.pointerStart.x;
    const dy = e.clientY - S.pointerStart.y;
    S.pointerStart = null;
    pointerTurn(dx, dy);
  });

  canvas.addEventListener('pointercancel', function () { S.pointerStart = null; });

  $('snake-start').addEventListener('click', startRun);
  $('snake-pause').addEventListener('click', function () {
    if (S.phase === 'paused') setPaused(false);
    else setPaused(true);
  });

  const pad = $('snake-pad');
  if (pad) {
    pad.addEventListener('click', function (ev) {
      const btn = ev.target.closest('[data-dir]');
      if (btn) turn(btn.getAttribute('data-dir'));
    });
  }

  document.addEventListener('keydown', function (e) {
    if (Result.isOpen()) return;
    if (e.ctrlKey || e.metaKey || e.altKey) return;
    const tag = (e.target.tagName || '').toLowerCase();
    if (tag === 'input' || tag === 'textarea' || tag === 'select') return;

    const map = {
      ArrowUp: 'up', ArrowDown: 'down', ArrowLeft: 'left', ArrowRight: 'right',
      w: 'up', a: 'left', s: 'down', d: 'right',
      W: 'up', A: 'left', S: 'down', D: 'right',
    };
    const dir = map[e.key];
    if (dir) {
      e.preventDefault();
      turn(dir);
    } else if (e.key === 'Escape' && S.phase === 'running') {
      e.preventDefault();
      setPaused(true);
    }
  });

  document.addEventListener('visibilitychange', function () {
    if (document.hidden && S.phase === 'running') setPaused(true);
  });

  let resizeTimer = 0;
  window.addEventListener('resize', function () {
    fitCanvas();
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(fitCanvas, 80);
  });

  if (document.fonts && document.fonts.ready) {
    document.fonts.ready.then(fitCanvas).catch(function () {});
  }

  // ---------------------------------------------------------------- Init

  const diffGroup = $('snake-diff');
  if (diffGroup) {
    diffGroup.addEventListener('click', function (ev) {
      const btn = ev.target.closest('.diff-btn');
      if (!btn) return;
      if (btn.tagName === 'A') {
        if (S.daily || S.phase !== 'idle') ev.preventDefault();
        return;
      }
      if (btn.disabled) return;
      S.difficulty = btn.getAttribute('data-diff');
      loadBest();
      updateHud();
      syncDiffButtons();
    });
  }

  S.daily = !P.isGuest && new URLSearchParams(location.search).get('daily') === '1';
  if (!S.daily) S.difficulty = P.difficultyFromUrl(['easy', 'medium', 'hard'], S.difficulty);
  const bossStart = !S.daily && new URLSearchParams(location.search).get('boss') === '1'
    && root.querySelector('#snake-diff .diff-btn[data-diff="boss"]') !== null;
  if (bossStart) S.difficulty = 'boss';

  syncDiffButtons();
  updatePauseButton();
  if (S.daily) loadDailyMeta();
  resetRun();
  fitCanvas();
  if (bossStart) startRun();
  requestAnimationFrame(loop);
})();
