/**
 * NEXUS Arcade – Flattervogel
 * ============================================================
 * Canvas-Spiel mit fester Schrittweite (60 Hz) und Ganzzahl-Physik in
 * 1/16 px. Die Simulation ist bit-identisch zu flappy_replay() in
 * includes/flappy.php; der Server spielt die Runde aus Seed und
 * Flügelschlag-Frames nach und vergibt die Punkte.
 *
 * Vanilla JS · nutzt window.Platform für Session, Punkte & Bestwert.
 */
(function () {
  'use strict';

  const root = document.querySelector('.gp-flappy');
  if (!root) return;

  const P = window.Platform || {
    isGuest: true,
    post: async function () { return { ok: false }; },
    submitResult: async function () { return null; },
    toast: function () {},
    url: function (path) { return '/' + path; },
  };
  const $ = function (id) { return document.getElementById(id); };

  const canvas = $('flappy-canvas');
  if (!canvas) return;
  const ctx = canvas.getContext('2d');
  if (!ctx) return;

  // Bestwert je Schwierigkeitsgrad (Leicht/Mittel/Schwer getrennt).
  const LS_BEST_PREFIX = 'nexus_flappy_best_';
  const MIN_SCORED_SECONDS = 3;
  // Vorrat an Röhrenlücken, die schon bekannt sind (für das breite Vollbild).
  const AHEAD_PIPES = 8;

  // Fallback, falls die API keine Konfiguration liefert (Gast/Fehler).
  const FALLBACK = {
    fps: 60, scale: 16,
    world_w: 360, world_h: 640, ground_h: 80,
    bird_x: 96, bird_y: 300, bird_r: 12,
    gravity: 8, flap: -120, max_fall: 200, scroll: 36,
    pipe_w: 60, gap_h: 150, interval: 96, margin: 64,
    max_frames: 21600,
  };

  const S = {
    difficulty: 'medium',
    daily: false,        // Tagesflug (?daily=1) – ein Versuch pro Tag, Seed vom Server
    dailyMeta: null,
    cfg: FALLBACK,
    seed: 0,
    rng: null,
    token: null,
    phase: 'idle',        // idle | starting | running | over
    y: 0, vy: 0,
    pipes: [], frame: 0, flaps: [], pendingFlap: false, score: 0,
    startedAt: 0,
    best: 0,
    acc: 0, last: 0,
    dpr: 1,
    ahead: [],           // Lücken der noch nicht eingeflogenen Röhren
  };

  function bestKey() {
    return LS_BEST_PREFIX + S.difficulty;
  }

  /** Bestwert der aktuell gewählten Stufe in den Zustand laden. */
  function loadBest() {
    try { S.best = parseInt(localStorage.getItem(bestKey()) || '0', 10) || 0; }
    catch (e) { S.best = 0; /* gesperrt */ }
  }

  loadBest();

  // ---------------------------------------------------------------- RNG

  /**
   * mulberry32 – MUSS bit-identisch zu rng2048_next() in
   * includes/game2048.php sein, damit der Server die Runde nachspielen kann.
   */
  function createRng(state) {
    let a = state | 0;
    return function () {
      a = (a + 0x6D2B79F5) | 0;
      let t = Math.imul(a ^ (a >>> 15), 1 | a);
      t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
      return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
  }

  // ---------------------------------------------------------------- Zustand

  /**
   * Lücke der nächsten Röhre – identisch zur Rechnung in flappy_replay().
   * Die Werte werden auf Vorrat gezogen, damit das breite Vollbild auch
   * Röhren zeigen kann, die noch nicht in die Simulation eingeflogen sind.
   */
  function drawGap() {
    const c = S.cfg;
    const u = c.scale;
    const gapH = c.gap_h * u;
    const margin = c.margin * u;
    const floorY = (c.world_h - c.ground_h) * u;
    const span = (floorY - gapH - margin) - margin + 1;
    return margin + Math.floor(S.rng() * span);
  }

  function resetRun() {
    const c = S.cfg;
    S.y = c.bird_y * c.scale;
    S.vy = 0;
    S.pipes = [];
    S.frame = 0;
    S.flaps = [];
    S.pendingFlap = false;
    S.score = 0;
    S.acc = 0;
    S.last = 0;
    S.rng = createRng(S.seed);
    S.ahead = [];
    for (let i = 0; i < AHEAD_PIPES; i++) S.ahead.push(drawGap());
    loadBest();
    updateHud();
  }

  function updateHud() {
    const score = $('flappy-score');
    if (score) score.textContent = String(S.score);
    const best = $('flappy-best');
    if (best) best.textContent = String(S.best);
  }

  // ---------------------------------------------------------------- Physik

  function step() {
    const c = S.cfg;
    const u = c.scale;
    const birdX = c.bird_x * u;
    const birdR = c.bird_r * u;
    const pipeW = c.pipe_w * u;
    const gapH = c.gap_h * u;
    const floorY = (c.world_h - c.ground_h) * u;

    // Eingabe dieses Frames
    if (S.pendingFlap) {
      S.pendingFlap = false;
      S.vy = c.flap;
      S.flaps.push(S.frame);
    }

    // Physik
    S.vy += c.gravity;
    if (S.vy > c.max_fall) S.vy = c.max_fall;
    S.y += S.vy;

    // Röhren bewegen
    for (let i = 0; i < S.pipes.length; i++) S.pipes[i].x -= c.scroll;

    // Neue Röhre
    if (S.frame % c.interval === 0) {
      S.pipes.push({
        x: c.world_w * u,
        gap: S.ahead.shift(),
        passed: false,
      });
      S.ahead.push(drawGap());
    }

    // Passierte Röhren zählen
    for (let i = 0; i < S.pipes.length; i++) {
      const p = S.pipes[i];
      if (!p.passed && p.x + pipeW <= birdX - birdR) {
        p.passed = true;
        S.score++;
        updateHud();
      }
    }

    // Kollision
    const top = S.y - birdR;
    const bottom = S.y + birdR;
    const left = birdX - birdR;
    const right = birdX + birdR;

    if (bottom >= floorY || top <= 0) { die(); return; }

    for (let i = 0; i < S.pipes.length; i++) {
      const p = S.pipes[i];
      if (right > p.x && left < p.x + pipeW) {
        if (top < p.gap || bottom > p.gap + gapH) { die(); return; }
      }
    }

    S.frame++;
  }

  function die() {
    if (S.phase !== 'running') return;
    S.phase = 'over';

    if (S.score > S.best) {
      S.best = S.score;
      try { localStorage.setItem(bestKey(), String(S.best)); } catch (e) { /* gesperrt */ }
    }
    updateHud();
    draw();
    finishRun();
  }

  // ---------------------------------------------------------------- Abschluss

  async function finishRun() {
    const elapsed = (Date.now() - S.startedAt) / 1000;
    let awarded = null;
    let note = '';

    if (P.isGuest) {
      note = 'Gastmodus – keine Punkte. <a href="' + P.url('register.php') + '">Jetzt registrieren</a>, um zu werten.';
    } else if (!S.token) {
      note = 'Diese Runde lief ohne Serverprüfung – keine Punkte.';
    } else if (elapsed < MIN_SCORED_SECONDS) {
      note = 'Runde unter ' + MIN_SCORED_SECONDS + ' Sekunden – nicht gewertet.';
    } else {
      awarded = await P.submitResult(S.token, { flaps: S.flaps });
      S.token = null;
      if (!awarded) note = 'Die Wertung konnte nicht gespeichert werden.';
    }

    showResult(awarded, note);
  }

  function showResult(awarded, note) {
    $('flappy-ov-title').textContent = S.daily ? 'Tagesflug beendet' : 'Runde beendet';

    const facts = $('flappy-ov-facts');
    facts.innerHTML = '';
    [['Röhren', String(S.score)], ['Bestwert', String(S.best)]].forEach(function (pair) {
      const wrap = document.createElement('div');
      const strong = document.createElement('strong');
      strong.textContent = pair[1];
      wrap.appendChild(strong);
      wrap.appendChild(document.createTextNode(pair[0]));
      facts.appendChild(wrap);
    });

    let reward = '';
    if (awarded && awarded.points > 0) {
      reward = '💠 <strong>+' + awarded.points + ' Punkte</strong> · +' + awarded.xp + ' XP';
      if (awarded.personal_best) reward += '<br>🚀 Neuer persönlicher Rekord!';
      if (awarded.level_up) reward += '<br>⭐ Level-Up! Level ' + awarded.level + '!';
      (awarded.achievements || []).forEach(function (a) {
        reward += '<br>' + a.icon + ' <strong>' + a.name + '</strong>';
      });
    } else if (note) {
      reward = note;
    }

    const box = $('flappy-ov-reward');
    box.innerHTML = reward;
    box.hidden = !reward;

    const actions = $('flappy-ov-actions');
    actions.innerHTML = '';

    if (S.daily) {
      const board = document.createElement('a');
      board.className = 'btn btn-primary';
      board.href = P.url('daily.php');
      board.textContent = '🏆 Tagesrangliste';
      actions.appendChild(board);
    } else {
      const again = document.createElement('button');
      again.type = 'button';
      again.className = 'btn btn-primary';
      again.textContent = '🔄 Neue Runde';
      again.addEventListener('click', toIdle);
      actions.appendChild(again);
    }

    const back = document.createElement('a');
    back.className = 'btn btn-ghost';
    back.href = P.url('games.php');
    back.textContent = '📚 Zur Spieleübersicht';
    actions.appendChild(back);

    $('flappy-overlay').hidden = false;
  }

  // ---------------------------------------------------------------- Tagesflug & Stufe

  function syncDiffButtons() {
    const group = $('flappy-diff');
    if (!group) return;
    // Beim Tagesflug ist die Stufe vorgegeben, im Flug gesperrt.
    const locked = S.daily || S.phase === 'running' || S.phase === 'starting';
    group.querySelectorAll('.diff-btn').forEach(function (b) {
      const on = b.getAttribute('data-diff') === S.difficulty;
      b.classList.toggle('active', on);
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
      b.disabled = locked;
    });
  }

  /** Serie und Restzeit für das Tages-Banner holen. */
  async function loadDailyMeta() {
    if (P.isGuest || !P.get) return null;
    let res = null;
    try {
      res = await P.get('/daily.php?game_key=flappy');
    } catch (e) {
      return null;
    }
    if (!res || !res.ok) return null;
    S.dailyMeta = res;

    const banner = $('flappy-daily-banner');
    if (banner) banner.hidden = !S.daily;

    const streak = $('flappy-daily-streak');
    if (streak) streak.textContent = String((res.streak && res.streak.current) || 0);

    const cd = $('flappy-daily-countdown');
    if (cd && Number.isFinite(Number(res.ends_in))) {
      cd.setAttribute('data-ends-in', String(res.ends_in));
    }
    return res.games && res.games[0] ? res.games[0] : null;
  }

  /** Heute schon gespielt bzw. Versuch verbraucht. */
  function showDailyNotice(message) {
    $('flappy-ov-title').textContent = 'Tagesflug';
    const facts = $('flappy-ov-facts');
    facts.innerHTML = '';
    [['Heute', 'ein Versuch']].forEach(function (pair) {
      const wrap = document.createElement('div');
      const strong = document.createElement('strong');
      strong.textContent = pair[1];
      wrap.appendChild(strong);
      wrap.appendChild(document.createTextNode(pair[0]));
      facts.appendChild(wrap);
    });

    const box = $('flappy-ov-reward');
    box.textContent = message || 'Dein heutiger Versuch ist bereits gewertet.';
    box.hidden = false;

    const actions = $('flappy-ov-actions');
    actions.innerHTML = '';

    const board = document.createElement('a');
    board.className = 'btn btn-primary';
    board.href = P.url('daily.php');
    board.textContent = '🏆 Tagesrangliste';
    actions.appendChild(board);

    const free = document.createElement('button');
    free.type = 'button';
    free.className = 'btn btn-ghost';
    free.textContent = '🔄 Normale Runde';
    free.addEventListener('click', function () { S.daily = false; toIdle(); });
    actions.appendChild(free);

    $('flappy-overlay').hidden = false;
  }

  // ---------------------------------------------------------------- Start

  async function startRun() {
    // Nur aus dem Startfeld heraus – nie während eines laufenden Starts oder Flugs.
    if (S.phase !== 'idle') return;

    S.phase = 'starting';
    $('flappy-start').disabled = true;

    let token = null;
    let seed = 0;
    let cfg = FALLBACK;

    if (!P.isGuest) {
      try {
        const res = await P.post('/flappy-start.php', { difficulty: S.difficulty, daily: S.daily });
        if (res && res.ok && res.token) {
          token = res.token;
          seed = res.seed >>> 0;
          if (res.config) cfg = res.config;
          if (res.difficulty) S.difficulty = res.difficulty;
          S.daily = !!res.daily;
          if (S.daily) { loadDailyMeta(); syncDiffButtons(); }
        } else if (res && res.error) {
          // Tagesflug: bereits verbrauchter Versuch → eigener Hinweis statt Toast.
          S.phase = 'idle';
          $('flappy-start').disabled = false;
          syncDiffButtons();
          if (S.daily) showDailyNotice(res.error); else P.toast(res.error, 'error');
          return;
        }
      } catch (e) { /* ohne Session weiterspielen */ }
    }
    if (!token) seed = (Math.random() * 4294967296) >>> 0;

    S.cfg = cfg;
    S.seed = seed;
    S.token = token;

    resetRun();
    fitCanvas();

    S.phase = 'running';
    S.startedAt = Date.now();
    syncDiffButtons();
  }

  /**
   * Zurück ins Startfeld: Overlay schließen und warten, bis der Spieler
   * tippt bzw. die Leertaste drückt – erst dann beginnt eine neue Session.
   */
  function toIdle() {
    if (S.phase === 'running' || S.phase === 'starting') return;
    S.phase = 'idle';
    S.token = null;
    $('flappy-overlay').hidden = true;
    $('flappy-start').disabled = false;
    resetRun();
    syncDiffButtons();
    draw();
  }

  // ---------------------------------------------------------------- Rendering

  /**
   * Bühnenbreite aus der tatsächlichen Kopfhöhe ableiten: Über der Bühne
   * stehen Navbar, Titel, HUD, Werkzeugleiste und bei Gästen der Hinweis –
   * ihre Höhe variiert, deshalb wird gemessen statt geschätzt.
   */
  function fitStage() {
    if (!stage) return;
    const head = Math.round(stage.getBoundingClientRect().top + window.scrollY) + 14;
    root.style.setProperty('--flappy-head', head + 'px');
  }

  /**
   * Sichtbarer Weltausschnitt: Die Höhe ist immer das Feld (640 Weltenheiten),
   * die Breite folgt dem Seitenverhältnis. Im Vollbild ist sie breiter als das
   * Feld – dadurch zeigt das Spiel mehr Level links und rechts.
   */
  function viewMetrics() {
    const c = S.cfg;
    const dpr = S.dpr || 1;
    const ppu = Math.max(1, canvas.height / dpr) / c.world_h;
    const w = Math.max(1, canvas.width / dpr) / ppu;
    // Breiter als das Feld: mittig, Extrabreite hälftig links und rechts.
    // Schmaler: Vogel im Bild halten, an den Feldrändern klemmen.
    const x = w >= c.world_w
      ? (c.world_w - w) / 2
      : Math.min(Math.max(0, c.bird_x - w * 0.4), c.world_w - w);
    return { ppu: ppu, w: w, x: x };
  }

  function fitCanvas() {
    fitStage();
    const c = S.cfg;
    const dpr = Math.min(2, window.devicePixelRatio || 1);
    const w = Math.round(canvas.clientWidth || c.world_w);
    const h = Math.round(canvas.clientHeight || c.world_h);
    S.dpr = dpr;
    canvas.width = Math.round(w * dpr);
    canvas.height = Math.round(h * dpr);
    draw();
  }

  function drawPipe(x, gap) {
    const c = S.cfg;
    const floorY = c.world_h - c.ground_h;
    ctx.fillStyle = '#2f9e58';
    ctx.fillRect(x, 0, c.pipe_w, gap);
    ctx.fillRect(x, gap + c.gap_h, c.pipe_w, floorY - (gap + c.gap_h));
    ctx.fillStyle = '#267a45';
    ctx.fillRect(x - 3, Math.max(0, gap - 18), c.pipe_w + 6, 18);
    ctx.fillRect(x - 3, gap + c.gap_h, c.pipe_w + 6, 18);
  }

  function draw() {
    const c = S.cfg;
    const u = c.scale;
    const v = viewMetrics();
    const H = c.world_h;
    const floorY = H - c.ground_h;
    const left = v.x;
    const cx = v.x + v.w / 2;
    const dpr = S.dpr || 1;

    ctx.setTransform(dpr * v.ppu, 0, 0, dpr * v.ppu, -left * dpr * v.ppu, 0);

    const sky = ctx.createLinearGradient(0, 0, 0, H);
    sky.addColorStop(0, '#0b1026');
    sky.addColorStop(0.55, '#17324d');
    sky.addColorStop(1, '#0f2d1f');
    ctx.fillStyle = sky;
    ctx.fillRect(left, 0, v.w, H);

    // Röhren
    for (let i = 0; i < S.pipes.length; i++) {
      const p = S.pipes[i];
      const x = p.x / u;
      if (x + c.pipe_w < left) continue;
      drawPipe(x, p.gap / u);
    }

    // Noch nicht eingeflogene Röhren aus derselben Lückenfolge: Im normalen
    // Feld liegen sie hinter dem rechten Rand, im Vollbild füllen sie die Sicht
    // und laufen dort nahtlos in die Simulation über.
    const perFrame = c.scroll / u;
    const spacing = c.interval * perFrame;
    // Spawn-Frame der nächsten Röhre: das kleinste Vielfache von interval,
    // das noch nicht eingeflogen ist (Spawn passiert bei frame % interval === 0).
    let ax = c.world_w + (Math.ceil(S.frame / c.interval) * c.interval - S.frame) * perFrame;
    for (let i = 0; i < S.ahead.length && ax <= left + v.w; i++, ax += spacing) {
      drawPipe(ax, S.ahead[i] / u);
    }

    // Boden
    ctx.fillStyle = '#14301f';
    ctx.fillRect(left, floorY, v.w, c.ground_h);
    ctx.fillStyle = '#1d4a2f';
    ctx.fillRect(left, floorY, v.w, 6);

    // Vogel
    const bx = c.bird_x;
    const by = S.y / u;
    const r = c.bird_r;
    ctx.save();
    ctx.translate(bx, by);
    ctx.rotate(Math.max(-0.5, Math.min(0.9, S.vy / 260)));
    ctx.fillStyle = '#fde047';
    ctx.beginPath();
    ctx.arc(0, 0, r, 0, Math.PI * 2);
    ctx.fill();
    ctx.fillStyle = '#f59e0b';
    ctx.beginPath();
    ctx.ellipse(-2, 3, r * 0.55, r * 0.38, -0.4, 0, Math.PI * 2);
    ctx.fill();
    ctx.fillStyle = '#0b1026';
    ctx.beginPath();
    ctx.arc(4, -3, 2.2, 0, Math.PI * 2);
    ctx.fill();
    ctx.fillStyle = '#fb923c';
    ctx.beginPath();
    ctx.moveTo(r - 1, 0);
    ctx.lineTo(r + 6, 2);
    ctx.lineTo(r - 1, 4);
    ctx.closePath();
    ctx.fill();
    ctx.restore();

    // Punktestand
    ctx.fillStyle = 'rgba(255, 255, 255, .92)';
    ctx.font = '800 30px Orbitron, Inter, sans-serif';
    ctx.textAlign = 'center';
    ctx.fillText(String(S.score), cx, 56);

    if (S.phase === 'idle') {
      // Unterhalb des Vogels, damit er beim Start sichtbar bleibt.
      const hintY = H - 214;
      const bandW = Math.min(v.w, 420);
      ctx.fillStyle = 'rgba(6, 10, 20, .55)';
      ctx.fillRect(cx - bandW / 2, hintY, bandW, 96);
      ctx.fillStyle = '#fff';
      ctx.font = '700 18px Inter, sans-serif';
      ctx.fillText('Tippen oder Leertaste', cx, hintY + 38);
      ctx.fillStyle = 'rgba(255, 255, 255, .75)';
      ctx.font = '500 14px Inter, sans-serif';
      ctx.fillText('startet den Flug', cx, hintY + 64);
    }
  }

  // ---------------------------------------------------------------- Vollbild

  const stage = root.querySelector('.flappy-stage');
  const fullBtn = $('flappy-full');

  // Ohne Element-Vollbild (z. B. iPhone/iPad-Safari) bleibt der Knopf versteckt.
  if (stage && fullBtn && document.fullscreenEnabled && stage.requestFullscreen) {
    fullBtn.hidden = false;
    fullBtn.addEventListener('click', function () {
      const done = document.fullscreenElement
        ? document.exitFullscreen()
        : stage.requestFullscreen();
      if (done && done.catch) done.catch(function () {});
    });
    document.addEventListener('fullscreenchange', function () {
      const active = document.fullscreenElement === stage;
      fullBtn.textContent = active ? '🗗 Vollbild beenden' : '⛶ Vollbild';
      fullBtn.setAttribute('aria-pressed', active ? 'true' : 'false');
      // Erst nach dem neuen Layout messen, sonst bleibt die alte Canvas-Größe.
      fitCanvas();
      requestAnimationFrame(fitCanvas);
    });
  }

  // ---------------------------------------------------------------- Loop

  function loop(now) {
    requestAnimationFrame(loop);
    if (S.phase !== 'running') return;

    if (!S.last) S.last = now;
    let dt = (now - S.last) / 1000;
    S.last = now;
    if (dt > 0.25) dt = 0.25;
    S.acc += dt;

    const stepDt = 1 / (S.cfg.fps || 60);
    let guard = 0;
    while (S.acc >= stepDt && S.phase === 'running' && guard++ < 8) {
      step();
      S.acc -= stepDt;
    }
    if (S.phase === 'running') draw();
  }

  // ---------------------------------------------------------------- Eingabe

  function flapInput() {
    if (S.phase === 'idle') { startRun(); return; }
    // Nur im Flug zählt der Schlag; 'starting' und 'over' ignorieren ihn.
    if (S.phase === 'running') S.pendingFlap = true;
  }

  canvas.addEventListener('pointerdown', function (e) {
    e.preventDefault();
    flapInput();
  });

  $('flappy-start').addEventListener('click', startRun);

  document.addEventListener('keydown', function (e) {
    if (e.ctrlKey || e.metaKey || e.altKey) return;
    const key = e.key;
    if (key !== ' ' && key !== 'Spacebar' && key !== 'ArrowUp' && key !== 'w' && key !== 'W') return;
    const tag = (e.target.tagName || '').toLowerCase();
    if (tag === 'input' || tag === 'textarea' || tag === 'select') return;
    e.preventDefault();
    flapInput();
  });

  document.addEventListener('visibilitychange', function () {
    if (document.hidden) {
      S.last = 0;
      S.acc = 0;
    }
  });

  // Zweite Messung kurz nach dem Resize: Beim Wechsel der Breakpoints steht
  // die neue Kopfhöhe erst nach dem Layout fest.
  let resizeTimer = 0;
  window.addEventListener('resize', function () {
    fitCanvas();
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(fitCanvas, 80);
  });

  // Die Web-Schriften laden später und verändern die Kopfhöhe – danach neu messen.
  if (document.fonts && document.fonts.ready) {
    document.fonts.ready.then(fitCanvas).catch(function () {});
  }

  // ---------------------------------------------------------------- Init

  // Schwierigkeitswahl (im Flug gesperrt, beim Tagesflug vorgegeben).
  const diffGroup = $('flappy-diff');
  if (diffGroup) {
    diffGroup.addEventListener('click', function (ev) {
      const btn = ev.target.closest('.diff-btn');
      if (!btn || btn.disabled) return;
      S.difficulty = btn.getAttribute('data-diff');
      loadBest();
      updateHud();
      syncDiffButtons();
    });
  }

  // Tagesflug: ?daily=1 – Gäste spielen ohne Tageswertung.
  S.daily = !P.isGuest && new URLSearchParams(location.search).get('daily') === '1';
  syncDiffButtons();
  if (S.daily) loadDailyMeta();

  resetRun();   // setzt Punktestand + Bestwert im HUD
  fitCanvas();  // Größe setzen und Startbild zeichnen
  requestAnimationFrame(loop);
})();
