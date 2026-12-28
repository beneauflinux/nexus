/**
 * NEXUS Arcade – Snake
 * ============================================================
 * Quadratisches Gitter mit zwei Versionen:
 *   Original – nur Äpfel.
 *   Extra    – Goldäpfel und Regenbogen-Früchte als Superfoods.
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
  const VARIANT_LABELS = (function () {
    const labels = { original: 'Original', extra: 'Extra' };
    root.querySelectorAll('#snake-variants [data-variant]').forEach(function (btn) {
      const key = btn.getAttribute('data-variant');
      const title = btn.querySelector('.variant-title');
      if (key && title && title.textContent.trim()) labels[key] = title.textContent.trim();
    });
    return labels;
  })();
  const SUPER_BONUS = { gold: 5, rainbow: 15 };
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

  // Spiel-Looks: nur Farben. Fehlende Werte fallen auf den Standard zurück.
  const LOOKS = Object.assign({
    snake_light: '#a7f3d0', snake_mid: '#4ade80', snake_dark: '#22c55e',
    snake_head: '#86efac', snake_outline: '#14532d',
    food_light: '#fca5a5', food_body: '#ef4444', food_dark: '#991b1b',
    food_stem: '#78350f', food_leaf: '#4ade80', rainbow_food: false,
    board_sky_top: '#071b14', board_sky_mid: '#0a241a', board_sky_bottom: '#04120d',
    board_bg: 'rgba(4, 26, 18, .92)', board_check: 'rgba(134, 239, 172, .035)',
    board_line: 'rgba(134, 239, 172, .055)', board_wall: 'rgba(74, 222, 128, .32)',
  }, (function () {
    try {
      const parsed = JSON.parse(root.getAttribute('data-looks') || '{}');
      return parsed && typeof parsed === 'object' ? parsed : {};
    } catch (e) { return {}; }
  })());

  // Effekt-Slot: Schweif hinter der Schlange. Nur Anzeige, außerhalb von S.
  // Weltkoordinaten (Spalte + 0.5, Zeile + 0.5) werden erst beim Zeichnen in
  // Bildschirmpunkte umgerechnet, damit ein Skalieren den Schweif nicht versetzt.
  const FX_IDS = ['trail', 'sparkle', 'stars'];
  const FX = {
    trail: window.GameEffects ? window.GameEffects.createTrail(12) : null,
  };

  function effectActive() {
    return window.GameEffects ? window.GameEffects.effectId(root, FX_IDS, 'snake') : '';
  }

  function clearEffectTrail() {
    if (FX.trail) FX.trail.clear();
  }

  const FALLBACK = {
    cols: 22, rows: 22,
    start_x: 11, start_y: 11, start_len: 3, start_dir: 'right',
    tps: 8, max_ticks: 18000, max_moves: 5000,
    obstacles: [], boss_target: 0, boss_elite: 0,
    variant: 'original', superfoods: false,
  };

  const S = {
    difficulty: 'medium',
    variant: 'original',
    daily: false,
    cfg: FALLBACK,
    seed: 0,
    rng: null,
    token: null,
    phase: 'idle',        // idle | starting | running | paused | over
    body: [],             // Kopf zuerst, Schwanz zuletzt
    dir: 'right',
    queue: [],
    food: null,           // [x, y, type]
    spawnIndex: 1,
    obstacles: {},
    score: 0,
    bonus: 0,
    gold: 0,
    rainbow: 0,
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

  function bestKey() { return LS_BEST_PREFIX + S.variant + '_' + S.difficulty; }
  function variantLabel() { return VARIANT_LABELS[S.variant] || 'Original'; }

  function loadBest() {
    if (!P.isGuest) {
      const group = serverBests[S.variant] && typeof serverBests[S.variant] === 'object'
        ? serverBests[S.variant]
        : {};
      S.best = Math.max(0, parseInt(group[S.difficulty] || '0', 10) || 0);
      return;
    }
    try {
      let raw = localStorage.getItem(bestKey());
      // Alter lokaler Bestwert nur für Original übernehmen.
      if (raw === null && S.variant === 'original') {
        raw = localStorage.getItem(LS_BEST_PREFIX + S.difficulty);
      }
      S.best = parseInt(raw || '0', 10) || 0;
    } catch (e) { S.best = 0; /* gesperrt */ }
  }

  function applyBests(bests) {
    if (!bests || typeof bests !== 'object') return;
    // Neue Form: { original: {...}, extra: {...} }; alte flache Antwort bleibt gültig.
    const groups = (bests.original || bests.extra) ? bests : { original: bests };
    ['original', 'extra'].forEach(function (variant) {
      const group = groups[variant];
      if (!group || typeof group !== 'object') return;
      serverBests[variant] = serverBests[variant] || {};
      ['easy', 'medium', 'hard', 'boss'].forEach(function (difficulty) {
        const value = parseInt(group[difficulty], 10);
        if (Number.isFinite(value) && value >= 0) serverBests[variant][difficulty] = value;
      });
    });
    loadBest();
    updateHud();
  }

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

  /** Gegenstandsart – MUSS zu snake_food_type() in PHP passen. */
  function foodType(index) {
    if (S.variant !== 'extra') return 'apple';
    if (index > 0 && index % 20 === 0) return 'rainbow';
    if (index > 0 && index % 7 === 0) return 'gold';
    return 'apple';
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
    const cell = free[index];
    return [cell[0], cell[1], foodType(S.spawnIndex)];
  }

  function resetRun() {
    clearEffectTrail();
    S.obstacles = obstacleMap();
    S.body = [];
    const startLen = Math.max(1, parseInt(S.cfg.start_len, 10) || 3);
    for (let i = 0; i < startLen; i++) {
      S.body.push([(parseInt(S.cfg.start_x, 10) || 11) - i, parseInt(S.cfg.start_y, 10) || 11]);
    }
    S.dir = S.cfg.start_dir === 'up' || S.cfg.start_dir === 'down'
      || S.cfg.start_dir === 'left' || S.cfg.start_dir === 'right'
      ? S.cfg.start_dir : 'right';
    S.queue = [];
    S.score = 0;
    S.bonus = 0;
    S.gold = 0;
    S.rainbow = 0;
    S.ticks = 0;
    S.moves = [];
    S.filled = false;
    S.limit = false;
    S.spawnIndex = 1;
    S.rng = createRng(S.seed | 0);
    S.food = spawnFood();
    updateHud();
    draw();
  }

  function updateHud() {
    const score = $('snake-score');
    const length = $('snake-length');
    const best = $('snake-best');
    if (score) score.textContent = String(S.score);
    if (length) length.textContent = String(S.body.length);
    if (best) best.textContent = String(S.best);
    const meta = $('snake-best-meta');
    if (meta) meta.textContent = variantLabel() + ' · ' + (DIFF_LABELS[S.difficulty] || 'Mittel');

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

  // ---------------------------------------------------------------- Stufe & Version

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
    syncVariantButtons();
  }

  function syncVariantButtons() {
    const group = $('snake-variants');
    if (!group) return;
    const locked = S.daily || S.phase !== 'idle';
    group.querySelectorAll('.variant-btn').forEach(function (b) {
      const on = b.getAttribute('data-variant') === S.variant;
      b.classList.toggle('active', on);
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
      b.disabled = locked;
      if (locked) {
        b.setAttribute('title', S.daily
          ? 'Die Tages-Challenge läuft in der Original-Version.'
          : 'Während einer Runde nicht wechselbar.');
      } else {
        b.removeAttribute('title');
      }
    });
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

  async function startRun(startDir) {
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
        const res = await P.post('/snake-start.php', {
          difficulty: S.difficulty,
          variant: S.variant,
          daily: S.daily,
        });
        if (res && res.ok && res.token) {
          token = res.token;
          seed = res.seed >>> 0;
          if (res.config) cfg = res.config;
          if (res.difficulty) S.difficulty = res.difficulty;
          if (res.variant) S.variant = res.variant === 'extra' ? 'extra' : 'original';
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
    // Die Taste, die die Runde gestartet hat, gilt als erste Wendung.
    if (typeof startDir === 'string') turn(startDir);
  }

  function die() {
    if (S.phase !== 'running') return;
    clearEffectTrail();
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
    const superCount = S.gold + S.rainbow;
    const flavor = S.variant === 'extra'
      ? 'Extra · Superfoods: ' + superCount + ' · Bonus: +' + S.bonus
      : 'Original · nur Äpfel';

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
      subtitle: 'Futter: ' + S.score + ' · ' + flavor
        + (S.limit ? ' · Rundenlimit' : '') + (S.filled ? ' · Feld voll' : ''),
      stats: [
        { label: 'Futter', value: S.score },
        { label: 'Länge', value: S.body.length },
        ...(S.variant === 'extra' ? [{ label: 'Superfoods', value: superCount }] : []),
        ...(S.bonus > 0 ? [{ label: 'Bonus', value: '+' + S.bonus }] : []),
        { label: 'Version', value: variantLabel() },
        ...(boss ? [
          { label: 'Boss-Ziel', value: S.bossTarget },
          { label: 'Meister ab', value: S.bossElite },
        ] : []),
        { label: 'Bestwert · ' + variantLabel() + ' · ' + (DIFF_LABELS[S.difficulty] || 'Mittel'), value: S.best },
      ],
      rewardHtml: Result.rewardHtml(awarded),
      note: note,
      quickStart: !S.daily && (P.isGuest || !!awarded),
      quickStartDelay: 350,
      quickStartReducedDelay: 90,
      actions: actions,
      // Nach dem X zurück ins Startmenü: Stufe/Version wählen und neu starten.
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

  /** Startet eine idle-Runde oder wendet die Richtung im laufenden Spiel an. */
  function turnOrStart(dir) {
    if (S.phase === 'idle') startRun(dir);
    else turn(dir);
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
    if (FX.trail && effectActive()) FX.trail.push(nx + 0.5, ny + 0.5, 0);
    if (eat) {
      const type = S.food[2] || 'apple';
      S.score++;
      if (type === 'gold') {
        S.gold++;
        S.bonus += SUPER_BONUS.gold;
      } else if (type === 'rainbow') {
        S.rainbow++;
        S.bonus += SUPER_BONUS.rainbow;
        // Die Regenbogen-Frucht kürzt die Schlange um zwei Felder.
        let removed = 0;
        while (removed < 2 && S.body.length > 3) {
          S.body.pop();
          removed++;
        }
      }
      S.spawnIndex++;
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

  function fitCanvas() {
    const dpr = Math.min(2, window.devicePixelRatio || 1);
    const w = Math.round(canvas.clientWidth || 360);
    const h = Math.round(canvas.clientHeight || 360);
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

  /** Klassischer Apfel mit Stiel und Blatt; Gold und Regenbogen als Varianten. */
  function drawFood(cx, cy, cell, type, pulse) {
    const r = cell * 0.37 + pulse * cell * 0.02;

    ctx.save();
    ctx.fillStyle = 'rgba(0, 0, 0, .28)';
    ctx.beginPath();
    ctx.ellipse(cx, cy + r * 0.82, r * 0.8, r * 0.3, 0, 0, Math.PI * 2);
    ctx.fill();

    let fill;
    if (type === 'rainbow' || (type === 'apple' && LOOKS.rainbow_food)) {
      if (typeof ctx.createConicGradient === 'function') {
        fill = ctx.createConicGradient(-Math.PI / 2, cx, cy);
        ['#f87171', '#fbbf24', '#4ade80', '#38bdf8', '#a78bfa', '#f472b6', '#f87171']
          .forEach(function (color, i) { fill.addColorStop(i / 6, color); });
      } else {
        fill = ctx.createLinearGradient(cx - r, cy - r, cx + r, cy + r);
        fill.addColorStop(0, '#f472b6');
        fill.addColorStop(0.5, '#fbbf24');
        fill.addColorStop(1, '#38bdf8');
      }
      ctx.shadowColor = 'rgba(244, 114, 182, .75)';
      ctx.shadowBlur = 9 + pulse * 7;
    } else if (type === 'gold') {
      fill = ctx.createRadialGradient(cx - r * 0.35, cy - r * 0.45, r * 0.12, cx, cy, r * 1.15);
      fill.addColorStop(0, '#fef9c3');
      fill.addColorStop(0.45, '#facc15');
      fill.addColorStop(1, '#b45309');
      ctx.shadowColor = 'rgba(250, 204, 21, .8)';
      ctx.shadowBlur = 10 + pulse * 7;
    } else {
      fill = ctx.createRadialGradient(cx - r * 0.35, cy - r * 0.45, r * 0.12, cx, cy, r * 1.15);
      fill.addColorStop(0, LOOKS.food_light);
      fill.addColorStop(0.35, LOOKS.food_body);
      fill.addColorStop(1, LOOKS.food_dark);
      ctx.shadowColor = 'rgba(239, 68, 68, .5)';
      ctx.shadowBlur = 5 + pulse * 4;
    }

    // Apfelkörper: zwei Bögen mit leichter Delle oben.
    ctx.fillStyle = fill;
    ctx.beginPath();
    ctx.moveTo(cx, cy - r * 0.22);
    ctx.bezierCurveTo(cx - r * 1.18, cy - r * 1.05, cx - r * 1.12, cy + r * 0.82, cx, cy + r * 0.96);
    ctx.bezierCurveTo(cx + r * 1.12, cy + r * 0.82, cx + r * 1.18, cy - r * 1.05, cx, cy - r * 0.22);
    ctx.fill();
    ctx.restore();

    // Stiel
    ctx.strokeStyle = type === 'gold' ? '#92400e' : LOOKS.food_stem;
    ctx.lineWidth = Math.max(1.2, cell * 0.07);
    ctx.lineCap = 'round';
    ctx.beginPath();
    ctx.moveTo(cx, cy - r * 0.7);
    ctx.quadraticCurveTo(cx + r * 0.1, cy - r * 1.12, cx + r * 0.3, cy - r * 1.24);
    ctx.stroke();

    // Blatt
    ctx.fillStyle = type === 'gold' ? '#fde68a' : LOOKS.food_leaf;
    ctx.beginPath();
    ctx.ellipse(cx + r * 0.5, cy - r * 1.04, r * 0.36, r * 0.17, -0.55, 0, Math.PI * 2);
    ctx.fill();

    // Glanz
    ctx.fillStyle = 'rgba(255, 255, 255, .55)';
    ctx.beginPath();
    ctx.ellipse(cx - r * 0.38, cy - r * 0.3, r * 0.17, r * 0.3, -0.5, 0, Math.PI * 2);
    ctx.fill();

    // Funkeln für Superfoods
    if (type !== 'apple') {
      const spark = r * (0.9 + pulse * 0.15);
      ctx.strokeStyle = 'rgba(255, 255, 255, .9)';
      ctx.lineWidth = Math.max(1, cell * 0.055);
      ctx.lineCap = 'round';
      [[1, -1], [-1, 1]].forEach(function (dir) {
        const sx = cx + dir[0] * spark;
        const sy = cy + dir[1] * spark * 0.75;
        ctx.beginPath();
        ctx.moveTo(sx - cell * 0.07, sy);
        ctx.lineTo(sx + cell * 0.07, sy);
        ctx.moveTo(sx, sy - cell * 0.07);
        ctx.lineTo(sx, sy + cell * 0.07);
        ctx.stroke();
      });
    }
  }

  /** Schlange als durchgehender Körper mit Kopf, Augen und Zunge. */
  function drawSnake(cell, ox, oy) {
    if (!S.body.length) return;

    const points = S.body.map(function (seg) {
      return [ox + (seg[0] + 0.5) * cell, oy + (seg[1] + 0.5) * cell];
    });

    function trace() {
      ctx.beginPath();
      ctx.moveTo(points[0][0], points[0][1]);
      for (let i = 1; i < points.length; i++) ctx.lineTo(points[i][0], points[i][1]);
    }

    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';

    // Dunkle Kontur
    trace();
    ctx.strokeStyle = LOOKS.snake_outline;
    ctx.lineWidth = cell * 0.84;
    ctx.stroke();

    // Körperverlauf von hell (oben) nach sattgrün (unten)
    const bodyGradient = ctx.createLinearGradient(0, oy, 0, oy + S.cfg.rows * cell);
    bodyGradient.addColorStop(0, LOOKS.snake_light);
    bodyGradient.addColorStop(0.45, LOOKS.snake_mid);
    bodyGradient.addColorStop(1, LOOKS.snake_dark);
    trace();
    ctx.strokeStyle = bodyGradient;
    ctx.lineWidth = cell * 0.66;
    ctx.stroke();

    // Rückenlinie als Glanz
    trace();
    ctx.strokeStyle = 'rgba(236, 253, 245, .38)';
    ctx.lineWidth = Math.max(1, cell * 0.15);
    ctx.stroke();

    // Segmentnähte auf geraden Stücken – klassischer Schlangen-Look.
    for (let i = 1; i < S.body.length - 1; i++) {
      const a = points[i - 1], p = points[i], b = points[i + 1];
      const inX = Math.sign(p[0] - a[0]), inY = Math.sign(p[1] - a[1]);
      const outX = Math.sign(b[0] - p[0]), outY = Math.sign(b[1] - p[1]);
      if (inX !== outX || inY !== outY) continue;
      const nx = -outY, ny = outX;
      ctx.strokeStyle = 'rgba(6, 78, 59, .32)';
      ctx.lineWidth = Math.max(1, cell * 0.05);
      ctx.beginPath();
      ctx.moveTo(p[0] - nx * cell * 0.25, p[1] - ny * cell * 0.25);
      ctx.lineTo(p[0] + nx * cell * 0.25, p[1] + ny * cell * 0.25);
      ctx.stroke();
    }

    // Schuppenpunkte
    for (let i = 2; i < S.body.length; i += 2) {
      const p = points[i];
      ctx.fillStyle = 'rgba(20, 83, 45, .2)';
      ctx.beginPath();
      ctx.arc(p[0], p[1] + cell * 0.08, Math.max(1, cell * 0.09), 0, Math.PI * 2);
      ctx.fill();
    }

    // Kopf
    const head = points[0];
    ctx.fillStyle = LOOKS.snake_head;
    ctx.strokeStyle = LOOKS.snake_outline;
    ctx.lineWidth = Math.max(1.4, cell * 0.09);
    ctx.beginPath();
    ctx.arc(head[0], head[1], cell * 0.46, 0, Math.PI * 2);
    ctx.fill();
    ctx.stroke();

    const d = DELTA[S.dir] || DELTA.right;
    const side = [-d[1], d[0]];
    [-1, 1].forEach(function (sign) {
      const ex = head[0] + d[0] * cell * 0.12 + side[0] * cell * 0.18 * sign;
      const ey = head[1] + d[1] * cell * 0.12 + side[1] * cell * 0.18 * sign;
      ctx.fillStyle = '#ffffff';
      ctx.beginPath();
      ctx.arc(ex, ey, Math.max(1.8, cell * 0.115), 0, Math.PI * 2);
      ctx.fill();
      ctx.fillStyle = '#0f172a';
      ctx.beginPath();
      ctx.arc(ex + d[0] * cell * 0.04, ey + d[1] * cell * 0.04, Math.max(1, cell * 0.06), 0, Math.PI * 2);
      ctx.fill();
    });

    // Zunge
    if (S.phase === 'running' && Math.sin(performance.now() / 170) > 0.2) {
      const tx = head[0] + d[0] * cell * 0.44;
      const ty = head[1] + d[1] * cell * 0.44;
      ctx.strokeStyle = '#fb7185';
      ctx.lineWidth = Math.max(1, cell * 0.055);
      ctx.lineCap = 'round';
      ctx.beginPath();
      ctx.moveTo(head[0] + d[0] * cell * 0.3, head[1] + d[1] * cell * 0.3);
      ctx.lineTo(tx, ty);
      ctx.lineTo(tx + d[0] * cell * 0.12 + side[0] * cell * 0.1, ty + d[1] * cell * 0.12 + side[1] * cell * 0.1);
      ctx.moveTo(tx, ty);
      ctx.lineTo(tx + d[0] * cell * 0.12 - side[0] * cell * 0.1, ty + d[1] * cell * 0.12 - side[1] * cell * 0.1);
      ctx.stroke();
    }
  }

  /** Zeichnet den Schweif verblassend hinter der Schlange. */
  function drawEffectTrail(effect, cell, ox, oy) {
    const trail = FX.trail;
    if (!trail || trail.size() < 2) return false;
    const glow = LOOKS.effect_glow || LOOKS.snake_mid || '#4ade80';
    const core = LOOKS.effect_core || LOOKS.snake_light || '#a7f3d0';
    const maxAlpha = 0.45;
    let drawn = false;
    ctx.save();
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';
    let prevX = 0;
    let prevY = 0;
    let hasPrev = false;
    trail.forEach(function (gx, gy, i, n) {
      const x = ox + gx * cell;
      const y = oy + gy * cell;
      const k = (i + 1) / n;
      if (hasPrev) {
        ctx.globalAlpha = maxAlpha * k * 0.85;
        ctx.strokeStyle = glow;
        ctx.lineWidth = cell * (effect === 'trail' ? 0.4 : 0.32) * (0.35 + 0.65 * k);
        ctx.beginPath();
        ctx.moveTo(prevX, prevY);
        ctx.lineTo(x, y);
        ctx.stroke();
        drawn = true;
      }
      if (effect === 'sparkle' && i % 2 === 0) {
        ctx.globalAlpha = maxAlpha * 0.9 * k;
        ctx.fillStyle = core;
        ctx.beginPath();
        ctx.arc(x + Math.sin(i * 2.3) * cell * 0.26, y + Math.cos(i * 1.9) * cell * 0.26,
          Math.max(1, cell * 0.09), 0, Math.PI * 2);
        ctx.fill();
      } else if (effect === 'stars' && i % 2 === 1) {
        ctx.globalAlpha = maxAlpha * 0.85 * k;
        ctx.strokeStyle = core;
        ctx.lineWidth = Math.max(1, cell * 0.06);
        const r = cell * 0.2 * (0.55 + 0.45 * k);
        ctx.beginPath();
        ctx.moveTo(x - r, y);
        ctx.lineTo(x + r, y);
        ctx.moveTo(x, y - r);
        ctx.lineTo(x, y + r);
        ctx.stroke();
      }
      prevX = x;
      prevY = y;
      hasPrev = true;
    });
    ctx.restore();
    return drawn;
  }

  function draw() {
    const dpr = S.dpr || 1;
    const W = canvas.width / dpr;
    const H = canvas.height / dpr;
    const cols = Math.max(1, parseInt(S.cfg.cols, 10) || 22);
    const rows = Math.max(1, parseInt(S.cfg.rows, 10) || 22);
    const cell = Math.min(W / cols, H / rows);
    const boardW = cell * cols;
    const boardH = cell * rows;
    const ox = (W - boardW) / 2;
    const oy = (H - boardH) / 2;

    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    ctx.clearRect(0, 0, W, H);

    // Hintergrund
    const sky = ctx.createLinearGradient(0, 0, 0, H);
    sky.addColorStop(0, LOOKS.board_sky_top);
    sky.addColorStop(0.55, LOOKS.board_sky_mid);
    sky.addColorStop(1, LOOKS.board_sky_bottom);
    ctx.fillStyle = sky;
    ctx.fillRect(0, 0, W, H);

    // Spielfeld
    ctx.fillStyle = LOOKS.board_bg;
    roundRect(ox - 2, oy - 2, boardW + 4, boardH + 4, Math.max(8, cell * 0.6));
    ctx.fill();

    // Klassisches Schachbrett, sehr dezent
    for (let y = 0; y < rows; y++) {
      for (let x = 0; x < cols; x++) {
        if ((x + y) % 2 !== 0) continue;
        ctx.fillStyle = LOOKS.board_check;
        ctx.fillRect(ox + x * cell, oy + y * cell, cell, cell);
      }
    }

    // Gitterlinien
    ctx.strokeStyle = LOOKS.board_line;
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

    // Wand
    ctx.strokeStyle = LOOKS.board_wall;
    ctx.lineWidth = 2;
    ctx.strokeRect(ox + 1, oy + 1, boardW - 2, boardH - 2);

    // Hindernisse
    Object.keys(S.obstacles).forEach(function (key) {
      const parts = key.split(',');
      const x = parseInt(parts[0], 10);
      const y = parseInt(parts[1], 10);
      const px = ox + x * cell;
      const py = oy + y * cell;
      ctx.fillStyle = '#4c1d2b';
      roundRect(px + 1, py + 1, cell - 2, cell - 2, Math.max(2, cell * 0.18));
      ctx.fill();
      ctx.strokeStyle = 'rgba(251, 113, 133, .4)';
      ctx.lineWidth = 1;
      roundRect(px + 1.5, py + 1.5, cell - 3, cell - 3, Math.max(2, cell * 0.18));
      ctx.stroke();
      ctx.fillStyle = 'rgba(251, 113, 133, .28)';
      ctx.beginPath();
      ctx.moveTo(px + cell / 2, py + cell * 0.28);
      ctx.lineTo(px + cell * 0.72, py + cell / 2);
      ctx.lineTo(px + cell / 2, py + cell * 0.72);
      ctx.lineTo(px + cell * 0.28, py + cell / 2);
      ctx.closePath();
      ctx.fill();
    });

    // Futter
    if (S.food) {
      const pulse = 0.5 + 0.5 * Math.sin(performance.now() / 190);
      drawFood(
        ox + S.food[0] * cell + cell / 2,
        oy + S.food[1] * cell + cell / 2,
        cell,
        S.food[2] || 'apple',
        pulse
      );
    }

    // Schweif: läuft mit, friert bei Pause ein, startet ohne alte Spur.
    const effect = effectActive();
    if (effect && (S.phase === 'running' || S.phase === 'paused') && FX.trail) {
      const shown = drawEffectTrail(effect, cell, ox, oy);
      if (shown) window.GameEffects.markApplied(root, effect);
      else window.GameEffects.markApplied(root, '');
    } else {
      if (S.phase !== 'paused') clearEffectTrail();
      if (window.GameEffects) window.GameEffects.markApplied(root, '');
    }

    drawSnake(cell, ox, oy);

    // Start-/Pause-Hinweis
    if (S.phase === 'idle' || S.phase === 'starting') {
      ctx.fillStyle = 'rgba(3, 15, 10, .7)';
      roundRect(W / 2 - Math.min(150, W / 2 - 10), H / 2 - 48, Math.min(300, W - 20), 96, 12);
      ctx.fill();
      ctx.fillStyle = '#ffffff';
      ctx.textAlign = 'center';
      ctx.font = '800 20px Manrope, Inter, sans-serif';
      ctx.fillText('Schlange starten', W / 2, H / 2 - 10);
      ctx.fillStyle = 'rgba(255, 255, 255, .72)';
      ctx.font = '500 13px Inter, sans-serif';
      ctx.fillText(variantLabel() + ' · 22 × 22', W / 2, H / 2 + 12);
      ctx.fillText('Pfeile · WASD · Wischen', W / 2, H / 2 + 32);
    } else if (S.phase === 'paused') {
      ctx.fillStyle = 'rgba(3, 15, 10, .74)';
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

  $('snake-start').addEventListener('click', function () { startRun(); });
  $('snake-pause').addEventListener('click', function () {
    if (S.phase === 'paused') setPaused(false);
    else setPaused(true);
  });

  const pad = $('snake-pad');
  if (pad) {
    pad.addEventListener('click', function (ev) {
      const btn = ev.target.closest('[data-dir]');
      if (!btn) return;
      turnOrStart(btn.getAttribute('data-dir'));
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
      turnOrStart(dir);
    } else if (e.key === 'Escape' && root.classList.contains('snake-fs') && !document.fullscreenElement) {
      // Fester Vollbild-Fallback ohne Browser-Vollbild: Escape beendet ihn.
      e.preventDefault();
      exitFullscreen();
    } else if (e.key === 'Escape' && S.phase === 'running') {
      e.preventDefault();
      setPaused(true);
    }
  });

  document.addEventListener('visibilitychange', function () {
    if (document.hidden && S.phase === 'running') setPaused(true);
  });

  // ---------------------------------------------------------------- Vollbild

  const fullBtn = $('snake-full');

  // Die Shell wird auch ohne Element-Vollbild (iPhone/iPad) fest über die Seite
  // gelegt. So löst kein Wischen mehr einen Seiten-Scroll aus.
  function layoutFullscreen() {
    const stage = root.querySelector('.snake-stage');
    if (!stage) return;
    if (!root.classList.contains('snake-fs')) {
      root.style.removeProperty('--snake-stage-size');
      fitCanvas();
      return;
    }

    const rect = root.getBoundingClientRect();
    const cs = getComputedStyle(root);
    const px = function (value) { return parseFloat(value) || 0; };
    const visible = function (el) {
      return !!el && !el.hidden && getComputedStyle(el).display !== 'none';
    };
    // Bühne, Boss-Leiste und Steuerung liegen in .snake-play. Für die Höhe
    // zählen alle sichtbaren Leisten außer der Bühne, dazu die Abstände beider
    // Raster. Neue Leisten werden so automatisch berücksichtigt.
    const play = stage.closest('.snake-play');
    const rootItems = Array.prototype.filter.call(root.children, visible);
    const playItems = play
      ? Array.prototype.filter.call(play.children, function (el) { return el !== stage && visible(el); })
      : [];
    const others = rootItems.filter(function (el) { return el !== play; }).concat(playItems);
    const used = others.reduce(function (sum, el) {
      return sum + el.getBoundingClientRect().height;
    }, 0)
      + px(cs.rowGap) * Math.max(0, rootItems.length - 1)
      + (play ? px(getComputedStyle(play).rowGap) * playItems.length : 0);
    const width = Math.max(120, rect.width - px(cs.paddingLeft) - px(cs.paddingRight));
    const height = Math.max(120, rect.height - px(cs.paddingTop) - px(cs.paddingBottom) - used);
    root.style.setProperty('--snake-stage-size', Math.min(width, height).toFixed(0) + 'px');
    fitCanvas();
  }

  // Fester Modus ohne Browser-Vollbild (iPhone/iPad). Ein fehlgeschlagener
  // Vollbild-Versuch darf ihn nicht über ein spätes fullscreenchange wieder
  // abschalten.
  let fallbackFullscreen = false;
  let fullscreenWanted = false;

  function fullscreenActive() {
    return document.fullscreenElement === root || root.classList.contains('snake-fs');
  }

  function syncFullButton() {
    if (!fullBtn) return;
    const active = fullscreenActive();
    fullBtn.textContent = active ? '🗗 Vollbild beenden' : '⛶ Vollbild';
    fullBtn.setAttribute('aria-pressed', active ? 'true' : 'false');
  }

  function applyFullscreenShell(active) {
    root.classList.toggle('snake-fs', active);
    document.documentElement.classList.toggle('snake-fs-open', active);
    syncFullButton();
    if (active) requestAnimationFrame(layoutFullscreen);
    else {
      root.style.removeProperty('--snake-stage-size');
      requestAnimationFrame(fitCanvas);
      setTimeout(fitCanvas, 120);
    }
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
          }).catch(function () {
            // Keine Freigabe (z. B. iPhone): fester Modus bleibt.
          });
        }
      } catch (e) {
        // Keine Freigabe: fester Modus bleibt.
      }
    }
  }

  function leaveNativeFullscreen() {
    if (!document.fullscreenElement) return;
    try {
      const done = document.exitFullscreen();
      if (done && done.catch) done.catch(function () {});
    } catch (e) {
      // Kein echtes Vollbild mehr offen.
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
      // Browser-Vollbild per Esc beendet; der feste Modus bleibt bestehen.
      fullscreenWanted = false;
      applyFullscreenShell(false);
    }
  });

  let resizeTimer = 0;
  window.addEventListener('resize', function () {
    layoutFullscreen();
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(function () { layoutFullscreen(); fitCanvas(); }, 80);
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

  const variantGroup = $('snake-variants');
  if (variantGroup) {
    variantGroup.addEventListener('click', function (ev) {
      const btn = ev.target.closest('.variant-btn');
      if (!btn || btn.disabled) return;
      const next = btn.getAttribute('data-variant');
      if (next !== 'original' && next !== 'extra') return;
      if (S.phase !== 'idle' || S.daily) return;
      S.variant = next;
      loadBest();
      updateHud();
      syncVariantButtons();
      draw();
    });
  }

  S.daily = !P.isGuest && new URLSearchParams(location.search).get('daily') === '1';
  if (!S.daily) {
    S.difficulty = P.difficultyFromUrl(['easy', 'medium', 'hard'], S.difficulty);
    const wantedVariant = new URLSearchParams(location.search).get('variant');
    if (wantedVariant === 'extra' || wantedVariant === 'original') S.variant = wantedVariant;
  }
  const bossStart = !S.daily && new URLSearchParams(location.search).get('boss') === '1'
    && root.querySelector('#snake-diff .diff-btn[data-diff="boss"]') !== null;
  if (bossStart) S.difficulty = 'boss';
  // Erst nach Stufe und Version aus der URL laden, sonst zeigt ein Direktlink
  // kurz (und ohne JavaScript dauerhaft) den Bestwert von Mittel/Original.
  loadBest();

  // ---------------------------------------------------------------- E2E-Hook
  // Nur mit ?e2e=1 aktiv: Die Browserprüfung steuert die Runde wie ein Spieler
  // und liest den Rundenstand. Die Wertung bleibt vollständig serverseitig.
  if (root.getAttribute('data-e2e') === '1'
      && new URLSearchParams(location.search).get('e2e') === '1') {
    window.__snakeE2E = {
      state: function () {
        return {
          phase: S.phase,
          seed: S.seed,
          score: S.score,
          ticks: S.ticks,
          length: S.body.length,
          variant: S.variant,
          difficulty: S.difficulty,
          daily: S.daily,
          dir: S.dir,
          queue: S.queue.length,
          body: S.body.map(function (seg) { return [seg[0], seg[1]]; }),
          food: S.food ? [S.food[0], S.food[1], S.food[2]] : null,
          obstacles: (Array.isArray(S.cfg.obstacles) ? S.cfg.obstacles : []).map(function (c) {
            return [Number(c[0]), Number(c[1])];
          }),
          cols: Number(S.cfg.cols) || 22,
          rows: Number(S.cfg.rows) || 22,
          moves: S.moves.slice(),
          bonus: S.bonus,
          gold: S.gold,
          rainbow: S.rainbow,
        };
      },
    };
  }

  syncDiffButtons();
  updatePauseButton();
  if (S.daily) loadDailyMeta();
  resetRun();
  fitCanvas();
  requestAnimationFrame(loop);
})();
