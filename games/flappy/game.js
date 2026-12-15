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
  const DAILY = !P.isGuest && new URLSearchParams(location.search).get('daily') === '1';
  const Result = window.GameResult;
  const resultMount = document.querySelector('.flappy-stage');

  const canvas = $('flappy-canvas');
  if (!canvas) return;
  const ctx = canvas.getContext('2d');
  if (!ctx) return;

  // Bestwert je Schwierigkeitsgrad (Leicht/Mittel/Schwer getrennt).
  const LS_BEST_PREFIX = 'nexus_flappy_best_';
  const MIN_SCORED_SECONDS = 3;
  const DIFF_LABELS = { easy: 'Leicht', medium: 'Mittel', hard: 'Schwer', boss: 'Boss' };

  // Serverseitige Bestwerte (gleicher Account auf allen Geräten). Bei
  // eingeloggten Nutzern ist ausschließlich der Server die Quelle; Gäste
  // nutzen weiterhin localStorage.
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
    sky_top: '#0b1026', sky_mid: '#17324d', sky_bottom: '#0f2d1f',
    pipe_body: '#2f9e58', pipe_cap: '#267a45',
    ground: '#14301f', ground_edge: '#1d4a2f',
    bird_body: '#fde047', bird_belly: '#f59e0b', bird_eye: '#0b1026', bird_beak: '#fb923c',
  }, (function () {
    try {
      const parsed = JSON.parse(root.getAttribute('data-looks') || '{}');
      return parsed && typeof parsed === 'object' ? parsed : {};
    } catch (e) { return {}; }
  })());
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
    daily: DAILY,
    cfg: FALLBACK,
    seed: 0,
    rng: null,
    token: null,
    phase: 'idle',        // idle | ready | starting | running | over
    y: 0, vy: 0,
    pipes: [], frame: 0, flaps: [], pendingFlap: false, score: 0,
    bossTarget: BOSS_TARGET,
    bossElite: BOSS_ELITE,
    limitReached: false,
    used25: false,       // Extra-Chance ab 25 Röhren
    used60: false,       // Extra-Chance ab 60 Röhren
    revives: [],         // Frames der genutzten Extra-Chancen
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
    if (!P.isGuest) {
      S.best = Math.max(0, parseInt(serverBests[S.difficulty] || '0', 10) || 0);
      return;
    }
    try { S.best = parseInt(localStorage.getItem(bestKey()) || '0', 10) || 0; }
    catch (e) { S.best = 0; /* gesperrt */ }
  }

  /** Vom Server gelieferte Bestwerte übernehmen (Start und Wertung). */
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
    S.limitReached = false;
    S.used25 = false;
    S.used60 = false;
    S.revives = [];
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
    const bestLabel = $('flappy-best-label');
    if (bestLabel) bestLabel.textContent = 'Bestwert · ' + (DIFF_LABELS[S.difficulty] || 'Mittel');
    const goal = $('flappy-boss-goal');
    const target = $('flappy-boss-target');
    if (target) target.textContent = String(S.bossTarget || 0);
    const elite = $('flappy-boss-elite');
    if (elite) elite.textContent = String(S.bossElite || 0);
    if (goal) goal.hidden = S.difficulty !== 'boss' || !(S.bossTarget > 0);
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
    // Dasselbe harte Limit wie im Server-Replay: Der Client darf nicht über
    // max_frames hinauslaufen, sonst wäre ein langer Flug nicht wertbar.
    if (c.max_frames > 0 && S.frame >= c.max_frames) {
      S.limitReached = true;
      die();
      return;
    }
  }

  function die() {
    if (S.phase !== 'running') return;
    S.phase = 'over';

    // Eingeloggte Nutzer bekommen den Bestwert erst nach der serverseitigen
    // Wertung. Ein abgelehnter oder nicht gespeicherter Lauf darf ihn nicht
    // lokal überschreiben.
    if (P.isGuest && S.score > S.best) {
      S.best = S.score;
      try { localStorage.setItem(bestKey(), String(S.best)); } catch (e) { /* gesperrt */ }
    }
    updateHud();
    draw();
    if (!S.limitReached && showReviveOffer()) return;
    finishRun();
  }

  // ---------------------------------------------------------------- Abschluss

  async function finishRun() {
    const elapsed = (Date.now() - S.startedAt) / 1000;
    let awarded = null;
    let note = '';

    if (P.isGuest) {
      note = Result.guestNote({ localBest: true });
    } else if (!S.token) {
      note = 'Diese Runde lief ohne Serverprüfung – keine Punkte.';
    } else if (elapsed < MIN_SCORED_SECONDS) {
      note = 'Runde unter ' + MIN_SCORED_SECONDS + ' Sekunden – nicht gewertet.';
    } else {
      awarded = await P.submitResult(S.token, { flaps: S.flaps, revives: S.revives });
      S.token = null;
      if (awarded) {
        // Der Server liefert die Bestwerte nach dem Speichern zurück – damit
        // erscheint auch ein Rekord, der auf einem anderen Gerät aufgestellt wurde.
        applyBests(awarded.bests);
      } else {
        note = 'Die Wertung konnte nicht gespeichert werden.';
      }
    }

    showResult(awarded, note);
  }

  /**
   * Extra-Chance anbieten: einmal ab 25 und einmal ab 60 Röhren.
   * Gibt true zurück, wenn das Angebot angezeigt wurde.
   */
  function showReviveOffer() {
    // Extra-Chance gibt es nur im Boss-Modus.
    if (S.difficulty !== 'boss') return false;
    if (S.daily) return false;
    // Am Frame-Limit ist kein Platz mehr für eine Fortsetzung.
    if (S.cfg.max_frames > 0 && S.frame + 1 >= S.cfg.max_frames) return false;

    let mark = 0;
    if (S.score >= 25 && !S.used25) mark = 25;
    else if (S.score >= 60 && !S.used60) mark = 60;
    if (!mark) return false;

    Result.show({
      mount: resultMount,
      gameKey: 'flappy',
      difficulty: S.difficulty,
      daily: false,
      autoActions: false,
      dismissible: false,
      enterAction: true,
      kicker: 'Extra Chance',
      tone: 'neutral',
      title: 'Noch ein Versuch',
      subtitle: 'Du hast ' + S.score + ' Röhren geschafft.',
      note: 'Du startest wieder bei ' + S.score + ' Röhren – tippe danach zum Losfliegen. '
        + 'Die Extra-Chance ab ' + mark + ' Röhren gilt einmal pro Runde.',
      stats: [
        { label: 'Röhren', value: S.score },
        { label: 'Bestwert', value: S.best },
      ],
      actions: [
        { label: 'Weiter bei ' + S.score, variant: 'primary', onClick: function () { reviveRun(mark); } },
        { label: 'Aufgeben', onClick: finishRun },
      ],
    });
    return true;
  }

  /** Nach der Extra-Chance weiterfliegen: neuer Start, Punkte bleiben. */
  function reviveRun(mark) {
    if (S.phase !== 'over' || S.revives.length >= 2) return;
    if (S.difficulty !== 'boss') return;
    if (mark === 25) S.used25 = true;
    else if (mark === 60) S.used60 = true;
    else return;

    S.revives.push(S.frame);
    S.y = S.cfg.bird_y * S.cfg.scale;
    S.vy = 0;
    S.pipes = [];
    S.pendingFlap = false;
    S.frame++;   // Der Todes-Frame wird nicht noch einmal simuliert.
    S.acc = 0;
    S.last = 0;
    // Wie am Anfang: erst das Startfeld zeigen und auf den ersten Tipp warten.
    // Der Flug läuft sonst sofort los und der Vogel fällt ungebremst.
    S.phase = 'ready';
    $('flappy-start').disabled = false;
    syncDiffButtons();
    draw();
  }

  function showResult(awarded, note) {
    const bestFact = 'Bestwert · ' + (DIFF_LABELS[S.difficulty] || 'Mittel');
    const boss = S.difficulty === 'boss';
    const bossWon = boss && !!(awarded && awarded.won);
    const bossTargetReached = boss && S.bossTarget > 0 && S.score >= S.bossTarget;
    const bossTitle = bossWon
      ? (S.bossElite > 0 && S.score >= S.bossElite ? 'Boss-Meister' : 'Boss bezwungen')
      : (bossTargetReached ? 'Boss-Ziel erreicht – nicht bestätigt' : 'Boss-Runde beendet');
    const actions = [];
    if (!S.daily) {
      actions.push({ label: 'Neue Runde', variant: 'primary', onClick: toIdle });
    }

    Result.show({
      mount: resultMount,
      gameKey: 'flappy',
      difficulty: S.difficulty,
      daily: S.daily,
      dailyRank: true,
      tone: boss ? (bossWon ? 'win' : 'neutral') : (awarded && awarded.personal_best ? 'win' : 'neutral'),
      title: S.daily ? 'Tages-Challenge beendet' : (boss ? bossTitle : 'Runde beendet'),
      subtitle: 'Röhren: ' + S.score + (S.limitReached ? ' · Rundenlimit' : ''),
      stats: [
        { label: 'Röhren', value: S.score },
        ...(boss ? [
          { label: 'Boss-Ziel', value: S.bossTarget },
          { label: 'Meister ab', value: S.bossElite },
        ] : []),
        { label: bestFact, value: S.best },
      ],
      rewardHtml: Result.rewardHtml(awarded),
      note: note,
      quickStart: !S.daily && (P.isGuest || !!awarded),
      quickStartDelay: 350,
      quickStartReducedDelay: 90,
      actions: actions,
      // Nach dem X zurück ins Startmenü: Stufe wählen und neue Runde starten.
      onClose: function () { S.daily = false; toIdle(); },
    });
  }

  // ---------------------------------------------------------------- Stufe

  function syncDiffButtons() {
    const group = $('flappy-diff');
    if (!group) return;
    // Während eines laufenden Spiels ist die Stufe gesperrt.
    const locked = S.daily || S.phase === 'running' || S.phase === 'starting'
      || S.phase === 'ready';
    group.querySelectorAll('.diff-btn').forEach(function (b) {
      const on = b.getAttribute('data-diff') === S.difficulty;
      b.classList.toggle('active', on);
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
      b.disabled = locked;
      // Bei einem <a> wirkt disabled nicht – der gesperrte Shop-Link darf
      // während einer Runde trotzdem nicht navigieren.
      if (b.tagName === 'A') {
        b.style.pointerEvents = locked ? 'none' : '';
        b.setAttribute('aria-disabled', locked ? 'true' : 'false');
        if (locked) b.setAttribute('tabindex', '-1'); else b.removeAttribute('tabindex');
      }
    });
  }

  // ---------------------------------------------------------------- Start

  async function startRun() {
    // Nur aus dem Startfeld heraus – nie während eines laufenden Starts oder Flugs.
    if (S.phase !== 'idle') return;

    S.phase = 'starting';
    $('flappy-start').disabled = true;
    syncDiffButtons();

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
          if (res.config && Number(res.config.boss_target) > 0) S.bossTarget = Number(res.config.boss_target);
          if (res.config && Number(res.config.boss_elite) > 0) S.bossElite = Number(res.config.boss_elite);
          if (res.difficulty) S.difficulty = res.difficulty;
          S.daily = !!res.daily;
          applyBests(res.bests);
          syncDiffButtons();
        } else if (res && res.error) {
          S.phase = 'idle';
          $('flappy-start').disabled = false;
          syncDiffButtons();
          P.toast(res.error, 'error');
          return;
        }
      } catch (e) { /* ohne Session weiterspielen */ }
    }
    // Ein Boss-Lauf ohne serverseitige Session wäre nicht wertbar und dürfte
    // weder Punkte noch den Erfolg auslösen.
    if (!token && S.difficulty === 'boss') {
      S.phase = 'idle';
      $('flappy-start').disabled = false;
      syncDiffButtons();
      P.toast('Der Boss-Modus braucht eine angemeldete, freigeschaltete Runde.', 'error');
      return;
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
   * Nach einer Extra-Chance: Der Flug wartet wie am Anfang auf den ersten
   * Tipp. Erst dann läuft die Simulation weiter.
   */
  function beginFlight() {
    if (S.phase !== 'ready') return;
    S.pendingFlap = true;
    S.phase = 'running';
    S.last = 0;
    S.acc = 0;
    $('flappy-start').disabled = true;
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
    Result.hide();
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

  /** Relative Helligkeit einer Hex-Farbe (WCAG), für lesbare Schrift auf dem Himmel. */
  function hexLuminance(hex) {
    const match = /^#([0-9a-f]{6})$/i.exec(String(hex || ''));
    if (!match) return 0;
    const channels = [0, 2, 4].map(function (offset) {
      const c = parseInt(match[1].slice(offset, offset + 2), 16) / 255;
      return c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4);
    });
    return 0.2126 * channels[0] + 0.7152 * channels[1] + 0.0722 * channels[2];
  }

  /**
   * Punktestand: Auf dunklen Himmeln bleibt die Zahl weiß wie bisher. Auf
   * hellem Himmel wäre Weiß kaum zu sehen, deshalb bekommt die Zahl dort die
   * dunkle Bodenfarbe des Looks. Die helle Kontur hält sie auch vor Röhren
   * lesbar, die hinter ihr durchziehen.
   */
  function drawScore(cx) {
    const lightSky = hexLuminance(LOOKS.sky_top) > 0.4;
    ctx.font = '800 30px Manrope, Inter, sans-serif';
    ctx.textAlign = 'center';
    if (!lightSky) {
      ctx.fillStyle = 'rgba(255, 255, 255, .92)';
      ctx.fillText(String(S.score), cx, 56);
      return;
    }
    ctx.lineJoin = 'round';
    ctx.lineWidth = 6;
    ctx.strokeStyle = 'rgba(255, 255, 255, .9)';
    ctx.strokeText(String(S.score), cx, 56);
    ctx.fillStyle = LOOKS.ground;
    ctx.fillText(String(S.score), cx, 56);
  }

  function drawPipe(x, gap) {
    const c = S.cfg;
    const floorY = c.world_h - c.ground_h;
    ctx.fillStyle = LOOKS.pipe_body;
    ctx.fillRect(x, 0, c.pipe_w, gap);
    ctx.fillRect(x, gap + c.gap_h, c.pipe_w, floorY - (gap + c.gap_h));
    ctx.fillStyle = LOOKS.pipe_cap;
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
    sky.addColorStop(0, LOOKS.sky_top);
    sky.addColorStop(0.55, LOOKS.sky_mid);
    sky.addColorStop(1, LOOKS.sky_bottom);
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
    ctx.fillStyle = LOOKS.ground;
    ctx.fillRect(left, floorY, v.w, c.ground_h);
    ctx.fillStyle = LOOKS.ground_edge;
    ctx.fillRect(left, floorY, v.w, 6);

    // Vogel
    const bx = c.bird_x;
    const by = S.y / u;
    const r = c.bird_r;
    ctx.save();
    ctx.translate(bx, by);
    ctx.rotate(Math.max(-0.5, Math.min(0.9, S.vy / 260)));
    ctx.fillStyle = LOOKS.bird_body;
    ctx.beginPath();
    ctx.arc(0, 0, r, 0, Math.PI * 2);
    ctx.fill();
    ctx.fillStyle = LOOKS.bird_belly;
    ctx.beginPath();
    ctx.ellipse(-2, 3, r * 0.55, r * 0.38, -0.4, 0, Math.PI * 2);
    ctx.fill();
    ctx.fillStyle = LOOKS.bird_eye;
    ctx.beginPath();
    ctx.arc(4, -3, 2.2, 0, Math.PI * 2);
    ctx.fill();
    ctx.fillStyle = LOOKS.bird_beak;
    ctx.beginPath();
    ctx.moveTo(r - 1, 0);
    ctx.lineTo(r + 6, 2);
    ctx.lineTo(r - 1, 4);
    ctx.closePath();
    ctx.fill();
    ctx.restore();

    // Punktestand
    drawScore(cx);

    if (S.phase === 'idle' || S.phase === 'ready') {
      // Unterhalb des Vogels, damit er beim Start sichtbar bleibt.
      const hintY = H - 214;
      const bandW = Math.min(v.w, 420);
      ctx.fillStyle = 'rgba(6, 10, 20, .55)';
      ctx.fillRect(cx - bandW / 2, hintY, bandW, 96);
      ctx.fillStyle = '#fff';
      ctx.font = '700 18px Inter, sans-serif';
      // Enter startet nur den Flug nach einer Extra-Chance; am Anfang startet
      // der fokussierte Start-Knopf.
      ctx.fillText(
        S.phase === 'ready' ? 'Tippen, Enter oder Leertaste' : 'Tippen oder Leertaste',
        cx,
        hintY + 38
      );
      ctx.fillStyle = 'rgba(255, 255, 255, .75)';
      ctx.font = '500 14px Inter, sans-serif';
      ctx.fillText('startet den Flug', cx, hintY + 64);
    }
  }

  // ---------------------------------------------------------------- Vollbild

  const stage = root.querySelector('.flappy-stage');
  const fullBtn = $('flappy-full');
  const fsExit = $('flappy-fs-exit');
  let fsFallback = false;
  let fsWanted = false;

  function fsActive() {
    return !!stage && (document.fullscreenElement === stage || stage.classList.contains('flappy-fs'));
  }

  function syncFullscreenButton() {
    if (!fullBtn) return;
    const active = fsActive();
    fullBtn.textContent = active ? '🗗 Vollbild beenden' : '⛶ Vollbild';
    fullBtn.setAttribute('aria-pressed', active ? 'true' : 'false');
  }

  /** Feste Bühne über der Seite; funktioniert auch ohne Element-Vollbild. */
  function applyFullscreenShell(active) {
    if (!stage) return;
    stage.classList.toggle('flappy-fs', active);
    document.documentElement.classList.toggle('flappy-fs-open', active);
    syncFullscreenButton();
    fitCanvas();
    requestAnimationFrame(fitCanvas);
    setTimeout(fitCanvas, 120);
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

  function enterFullscreen() {
    if (!stage) return;
    // Sofort den festen Modus zeigen, auch wenn der Browser nicht antwortet.
    fsWanted = true;
    fsFallback = true;
    applyFullscreenShell(true);

    if (document.fullscreenEnabled && stage.requestFullscreen) {
      try {
        const done = stage.requestFullscreen();
        if (done && done.then) {
          done.then(function () {
            if (!fsWanted) {
              leaveNativeFullscreen();
              return;
            }
            fsFallback = false;
            applyFullscreenShell(true);
          }).catch(function () {
            // Keine Freigabe (z. B. iPhone): fester Modus bleibt.
          });
        }
      } catch (e) {
        // Keine Freigabe: fester Modus bleibt.
      }
    }
  }

  function exitFullscreen() {
    fsWanted = false;
    fsFallback = false;
    leaveNativeFullscreen();
    applyFullscreenShell(false);
  }

  if (fullBtn) {
    fullBtn.hidden = false;
    fullBtn.addEventListener('click', function () {
      if (fsActive()) exitFullscreen();
      else enterFullscreen();
    });
  }
  if (fsExit) {
    fsExit.addEventListener('click', function (e) {
      e.preventDefault();
      e.stopPropagation();
      exitFullscreen();
    });
  }

  document.addEventListener('fullscreenchange', function () {
    if (document.fullscreenElement === stage) {
      if (!fsWanted) {
        leaveNativeFullscreen();
        return;
      }
      fsFallback = false;
      applyFullscreenShell(true);
    } else if (!fsFallback) {
      fsWanted = false;
      applyFullscreenShell(false);
    }
  });

  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape' || !stage) return;
    if (stage.classList.contains('flappy-fs') && !document.fullscreenElement) {
      e.preventDefault();
      exitFullscreen();
    }
  });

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
    // Nach einer Extra-Chance startet der erste Tipp den wartenden Flug.
    if (S.phase === 'ready') { beginFlight(); return; }
    // Nur im Flug zählt der Schlag; 'starting' und 'over' ignorieren ihn.
    if (S.phase === 'running') S.pendingFlap = true;
  }

  canvas.addEventListener('pointerdown', function (e) {
    e.preventDefault();
    flapInput();
  });

  $('flappy-start').addEventListener('click', function () {
    // Nach einer Extra-Chance setzt derselbe Knopf den laufenden Flug fort.
    if (S.phase === 'ready') beginFlight();
    else startRun();
  });

  document.addEventListener('keydown', function (e) {
    if (Result.isOpen()) return;
    if (e.ctrlKey || e.metaKey || e.altKey) return;
    const key = e.key;
    const tag = (e.target.tagName || '').toLowerCase();
    if (tag === 'input' || tag === 'textarea' || tag === 'select') return;
    // Nach einer Extra-Chance startet auch Enter den wartenden Flug. Am Anfang
    // löst Enter den fokussierten Start-Knopf aus; im Flug bleibt es wirkungslos.
    if (key === 'Enter') {
      if (e.repeat || S.phase !== 'ready' || tag === 'button' || tag === 'a') return;
      e.preventDefault();
      beginFlight();
      return;
    }
    if (key !== ' ' && key !== 'Spacebar' && key !== 'ArrowUp' && key !== 'w' && key !== 'W') return;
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

  // Schwierigkeitswahl (im Flug gesperrt).
  const diffGroup = $('flappy-diff');
  if (diffGroup) {
    diffGroup.addEventListener('click', function (ev) {
      const btn = ev.target.closest('.diff-btn');
      if (!btn) return;
      // Der gesperrte Shop-Link bleibt auch per Tastatur inert.
      if (btn.tagName === 'A') {
        if (S.daily || S.phase === 'running' || S.phase === 'starting') ev.preventDefault();
        return;
      }
      if (btn.disabled) return;
      S.difficulty = btn.getAttribute('data-diff');
      loadBest();
      updateHud();
      syncDiffButtons();
    });
  }

  // Direktlink aus der Rangliste (?difficulty=hard) übernimmt die Stufe.
  if (!S.daily) S.difficulty = P.difficultyFromUrl(['easy', 'medium', 'hard'], S.difficulty);
  const bossStart = !DAILY && new URLSearchParams(location.search).get('boss') === '1'
    && root.querySelector('#flappy-diff .diff-btn[data-diff="boss"]') !== null;
  if (bossStart) S.difficulty = 'boss';
  syncDiffButtons();

  resetRun();   // setzt Punktestand + Bestwert im HUD
  fitCanvas();  // Größe setzen und Startbild zeichnen
  requestAnimationFrame(loop);
})();
