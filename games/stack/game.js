/**
 * NEXUS Arcade – Stack Tower
 * ============================================================
 * Isometrischer Turm aus Blöcken: Der Block läuft über den Turm, ein Tipp
 * lässt ihn fallen. Was übersteht, wird abgeschnitten.
 *
 * Die Simulation ist bit-identisch zu stack_replay() in includes/stack.php:
 * 60 feste Schritte pro Sekunde, Ganzzahl-Rechnung in 1/1000 Blockbreiten.
 * Der Server spielt die Runde aus Seed und Tipp-Frames nach und vergibt die
 * Punkte.
 *
 * Vanilla JS · nutzt window.Platform für Session, Punkte & Bestwert.
 */
(function () {
  'use strict';

  const root = document.querySelector('.gp-stack');
  if (!root) return;

  const P = window.Platform || {
    isGuest: true,
    post: async function () { return { ok: false }; },
    submitResult: async function () { return null; },
    toast: function () {},
    url: function (path) { return '/' + path; },
  };
  const $ = function (id) { return document.getElementById(id); };
  const Result = window.GameResult;
  const resultMount = root.querySelector('.stack-stage');

  const canvas = $('stack-canvas');
  if (!canvas) return;
  const ctx = canvas.getContext('2d');
  if (!ctx) return;

  const LS_BEST_PREFIX = 'nexus_stack_best_';
  const MIN_SCORED_SECONDS = 3;
  const DIFF_LABELS = { easy: 'Leicht', medium: 'Mittel', hard: 'Schwer', expert: 'Experte', boss: 'Boss' };

  function formatBlocks(n) {
    return String(Math.max(0, parseInt(n, 10) || 0)).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
  }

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
  const EXPERT_REQUIREMENT = Math.max(0, parseInt(root.getAttribute('data-expert-requirement') || '500', 10) || 0);
  const EXPERT_UNLOCKED_SERVER = root.getAttribute('data-expert-unlocked') === '1';

  let expertUnlocked = EXPERT_UNLOCKED_SERVER;

  /** Freischaltung aus dem Server-Bestwert auf Schwer ableiten (nie für Gäste). */
  function expertUnlockedNow() {
    if (P.isGuest) return false;
    if (EXPERT_UNLOCKED_SERVER) return true;
    const hardBest = Math.max(0, parseInt(serverBests.hard || '0', 10) || 0);
    return EXPERT_REQUIREMENT > 0 && hardBest >= EXPERT_REQUIREMENT;
  }

  /**
   * Stufen-Knopf und Hinweis an den Bestwert anpassen. Schafft ein Konto die
   * 500 Blöcke auf Schwer, wird Experte so ohne Neuladen nutzbar.
   */
  function syncExpertUi() {
    if (!P.isGuest) {
      const hardBest = Math.max(0, parseInt(serverBests.hard || '0', 10) || 0);
      const bestEl = $('stack-expert-best');
      if (bestEl) bestEl.textContent = String(hardBest);
      if (!expertUnlocked && expertUnlockedNow()) expertUnlocked = true;
    }
    if (!expertUnlocked) return;
    const group = $('stack-diff');
    const lockedBtn = group ? group.querySelector('.diff-btn[data-locked]') : null;
    if (lockedBtn) {
      lockedBtn.removeAttribute('data-locked');
      lockedBtn.removeAttribute('aria-label');
      lockedBtn.removeAttribute('title');
      lockedBtn.setAttribute('data-diff', 'expert');
      lockedBtn.textContent = DIFF_LABELS.expert;
      lockedBtn.classList.remove('active');
      lockedBtn.setAttribute('aria-pressed', 'false');
    }
    const hint = $('stack-expert-hint');
    if (hint && hint.parentNode) hint.parentNode.removeChild(hint);
    syncDiffButtons();
  }

  // Spiel-Looks: Farbton-Verschiebung und Himmel. Nur Optik.
  const LOOKS = Object.assign({
    block_hue_shift: 0, block_saturation: 1,
    sky_inner: '#5fd0ff', sky_mid: '#2aa7ee', sky_outer: '#0b3d91',
  }, (function () {
    try {
      const parsed = JSON.parse(root.getAttribute('data-looks') || '{}');
      return parsed && typeof parsed === 'object' ? parsed : {};
    } catch (e) { return {}; }
  })());
  const hueShift = Number(LOOKS.block_hue_shift) || 0;
  const blockSat = Math.max(0, Number(LOOKS.block_saturation) || 1);

  // Effekt-Slot: Staub beim Aufsetzen, verstärkt bei perfekten Treffern.
  // Puffer, Teilchen und offene Landungen liegen außerhalb von S und damit
  // außerhalb des gespeicherten Zustands und von window.__stackE2E.state().
  const FX_IDS = ['dust', 'ember', 'gold'];
  const FX = {
    dust: window.GameEffects ? window.GameEffects.createDust(16) : null,
    pending: [],
    lastDraw: 0,
    applied: '',
  };

  function effectActive() {
    return window.GameEffects ? window.GameEffects.effectId(root, FX_IDS, 'stack') : '';
  }

  function clearEffectDust() {
    if (FX.dust) FX.dust.clear();
    FX.pending.length = 0;
    FX.lastDraw = 0;
    FX.applied = '';
    if (window.GameEffects) window.GameEffects.markApplied(root, '');
  }

  // Virtuelle Zeichenfläche (die Bühne ist 9:16).
  const VW = 360;
  const VH = 640;
  const COS30 = 0.8660254;
  const SIN30 = 0.5;
  const BASE_SCALE = 0.22;    // px je Einheit bei kurzem Turm (Obergrenze)

  // Fallback, falls die API keine Konfiguration liefert (Gast/Fehler).
  const FALLBACK = {
    fps: 60, scale: 1000, base_w: 1000, block_h: 520,
    perfect_tol: 14, speed_base: 18, speed_step: 1, speed_max: 40,
    travel_margin: 420, min_width: 90, max_blocks: 1000, max_frames: 60000,
    speed_num: 1, speed_den: 1, grow_streak: 3, grow_step: 60, grow_max: 1300,
  };

  const S = {
    difficulty: 'medium',
    daily: false,
    dailyMeta: null,
    cfg: FALLBACK,
    seed: 0,
    rng: null,
    token: null,
    phase: 'idle',        // idle | starting | running | over
    level: 1,             // Index des schwebenden Blocks
    blocks: [],           // alle stehenden Blöcke (0 = Grundblock)
    fp: { x0: -500, x1: 500, z0: -500, z1: 500 },
    axis: 'x', width: 1000, R: 720, speed: 22, tol: 36, side: 1, p: 0,
    t: 0, frame: 0, drops: [], pendingDrop: false,
    perfect: 0, flash: 0, hue: 250,
    streak: 0, grows: 0, growMsg: 0,
    best: 0,
    used25: false,       // Extra-Chance ab 25 Blöcken
    used60: false,       // Extra-Chance ab 60 Blöcken
    endReason: '',       // letzter Rundenende-Grund (nur Anzeige/Test)
    revives: [],         // Frames der genutzten Extra-Chancen
    bossTarget: BOSS_TARGET,
    bossElite: BOSS_ELITE,
    startedAt: 0,
    acc: 0, last: 0, time: 0,
    dpr: 1,
    centerX: VW / 2,
    camBaseY: 0, camValid: false,   // Kamerahöhe der laufenden Runde
  };

  // Nur auf dem Testserver: Zustand und Zeichen-Schalter für den Browser-Test.
  let drawEnabled = true;
  if (root.getAttribute('data-e2e') === '1') {
    window.__stackE2E = {
      state: function () {
        return {
          seed: S.seed, phase: S.phase, frame: S.frame, t: S.t, level: S.level, side: S.side,
          width: S.width, fp: { x0: S.fp.x0, x1: S.fp.x1, z0: S.fp.z0, z1: S.fp.z1 },
          pendingDrop: S.pendingDrop, difficulty: S.difficulty, perfect: S.perfect,
          score: Math.max(0, S.level - 1), revives: S.revives.slice(),
          used25: S.used25, used60: S.used60, endReason: S.endReason,
          maxBlocks: S.cfg.max_blocks, maxFrames: S.cfg.max_frames,
        };
      },
      setDrawEnabled: function (on) {
        drawEnabled = !!on;
      },
    };
  }

  function bestKey() {
    return LS_BEST_PREFIX + S.difficulty;
  }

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
    ['easy', 'medium', 'hard', 'expert', 'boss'].forEach(function (difficulty) {
      const value = parseInt(bests[difficulty], 10);
      if (Number.isFinite(value) && value >= 0) serverBests[difficulty] = value;
    });
    syncExpertUi();
    loadBest();
    updateHud();
  }

  loadBest();
  syncExpertUi();

  // ---------------------------------------------------------------- RNG

  /**
   * mulberry32 – MUSS bit-identisch zu rng2048_next() in
   * includes/game2048.php sein. Der erste Wert legt fest, von welcher Seite
   * der erste Block kommt (genau wie im Replay).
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

  // ---------------------------------------------------------------- Bewegung

  /** Position des Blocks (Mitte auf der Bewegungsachse) im Frame t. */
  function position(side, speed, t, R) {
    const p4 = 4 * R;
    const o = side > 0 ? 0 : 2 * R;
    const dir = side > 0 ? 1 : -1;
    const v = o + dir * speed * t;
    let u = ((v % p4) + p4) % p4;
    if (u > 2 * R) u = 4 * R - u;
    return u - R;
  }

  function hueFor(level) {
    return 232 + ((level * 13 + (S.seed % 29)) % 46);
  }

  /**
   * Plattform vergrößern – exakt dieselbe Ganzzahl-Rechnung wie
   * stack_grow_footprint() in includes/stack.php, sonst weicht das Replay ab.
   */
  function growPlatform(fp, cfg) {
    const half = Math.floor((cfg.grow_max || 1300) / 2);
    const step = Math.floor((cfg.grow_step || 0) / 2);
    if (step <= 0) return;
    ['x', 'z'].forEach(function (ax) {
      fp[ax + '0'] = Math.max(-half, fp[ax + '0'] - step);
      fp[ax + '1'] = Math.min(half, fp[ax + '1'] + step);
    });
  }

  /** Bewegungsdaten des schwebenden Blocks – identisch zu stack_block_setup(). */
  function startBlock() {
    const cfg = S.cfg;
    const axis = (S.level % 2 === 1) ? 'x' : 'z';
    const lo = S.fp[axis + '0'];
    const hi = S.fp[axis + '1'];
    const width = Math.max(1, hi - lo);
    // Der Block startet vollständig neben dem Turm (wie in stack_block_setup()).
    const R = width + cfg.travel_margin;

    let raw = cfg.speed_base + (S.level - 1) * cfg.speed_step;
    if (raw > cfg.speed_max) raw = cfg.speed_max;
    let speed = Math.floor(raw * cfg.speed_num / cfg.speed_den);
    if (speed < 1) speed = 1;

    S.axis = axis;
    S.width = width;
    S.R = R;
    S.speed = speed;
    // Perfekt-Fenster wie in stack_block_setup(): am Tempo ausgerichtet,
    // damit es immer zwei Frames je Seite breit ist.
    S.tol = Math.max(cfg.perfect_tol || 14, 2 * speed);
    S.hue = hueFor(S.level);
    S.t = -1;
    S.p = position(S.side, speed, 0, R);
  }

  /** Plattform in der Startgröße – beim Rundenstart und nach einer Extra-Chance. */
  function resetFootprint() {
    const half = Math.floor((S.cfg.base_w || 1000) / 2);
    S.fp = { x0: -half, x1: half, z0: -half, z1: half };
  }

  function resetRun() {
    clearEffectDust();
    resetFootprint();
    S.level = 1;
    S.blocks = [{ x0: S.fp.x0, x1: S.fp.x1, z0: S.fp.z0, z1: S.fp.z1, hue: hueFor(0) }];
    S.frame = 0;
    S.t = 0;
    S.drops = [];
    S.pendingDrop = false;
    S.perfect = 0;
    S.flash = 0;
    S.streak = 0;
    S.grows = 0;
    S.growMsg = 0;
    S.used25 = false;
    S.used60 = false;
    S.revives = [];
    S.endReason = '';     // neue Runde: alter Grund gehört nicht in den Test-Hook
    S.camValid = false;   // neue Runde beginnt wieder unten verankert

    S.rng = createRng(S.seed);
    S.side = S.rng() < 0.5 ? 1 : -1;

    startBlock();
    // Der erste Frame der Runde ist t = 0 (startBlock() setzt -1 für den
    // Folgeschritt nach einem Treffer).
    S.t = 0;
    S.p = position(S.side, S.speed, 0, S.R);
    loadBest();
    updateHud();
  }

  function updateHud() {
    const score = $('stack-score');
    if (score) score.textContent = String(Math.max(0, S.level - 1));
    const best = $('stack-best');
    if (best) best.textContent = String(S.best);
    const bestLabel = $('stack-best-label');
    if (bestLabel) bestLabel.textContent = 'Bestwert · ' + (DIFF_LABELS[S.difficulty] || 'Mittel');
    const perfect = $('stack-perfect');
    if (perfect) perfect.textContent = String(S.perfect);
    const goal = $('stack-boss-goal');
    const target = $('stack-boss-target');
    if (target) target.textContent = String(S.bossTarget || 0);
    const elite = $('stack-boss-elite');
    if (elite) elite.textContent = String(S.bossElite || 0);
    if (goal) goal.hidden = S.difficulty !== 'boss' || !(S.bossTarget > 0);
  }

  // ---------------------------------------------------------------- Schritt

  function step() {
    if (S.phase !== 'running') return;

    // Position genau dieses Frames – erst danach zählt der Schritt weiter.
    // Sonst rechnet der Client einen Tick versetzt zum Server-Replay.
    S.p = position(S.side, S.speed, S.t, S.R);

    if (S.pendingDrop) {
      S.pendingDrop = false;
      S.drops.push(S.frame);

      const axis = S.axis;
      const lo = S.fp[axis + '0'];
      const hi = S.fp[axis + '1'];
      const w = hi - lo;

      const bLo = S.p - Math.floor(w / 2);
      const bHi = bLo + w;
      const oLo = Math.max(lo, bLo);
      const oHi = Math.min(hi, bHi);
      const ov = oHi - oLo;

      if (ov <= 0) {
        // Turm verfehlt – die Runde endet mit diesem Tipp.
        endRun('miss');
        return;
      }

      let landingPerfect = false;
      if (ov >= w - S.tol) {
        // Perfekt: Breite bleibt vollständig erhalten und die Serie wächst.
        landingPerfect = true;
        S.perfect++;
        S.flash = 20;
        S.streak++;

        const need = S.cfg.grow_streak || 0;
        if (need > 0 && S.streak % need === 0) {
          const before = [S.fp.x0, S.fp.x1, S.fp.z0, S.fp.z1];
          growPlatform(S.fp, S.cfg);
          if (S.fp.x0 !== before[0] || S.fp.x1 !== before[1]
              || S.fp.z0 !== before[2] || S.fp.z1 !== before[3]) {
            S.grows++;
            S.growMsg = 90;
          }
        }
      } else {
        S.fp[axis + '0'] = oLo;
        S.fp[axis + '1'] = oHi;
        S.streak = 0;
      }

      // Der Block ist platziert: erst zählen, dann prüfen, ob die Runde
      // endet – sonst zeigt die Anzeige einen Block zu wenig.
      S.blocks.push({ x0: S.fp.x0, x1: S.fp.x1, z0: S.fp.z0, z1: S.fp.z1, hue: S.hue });
      // Landung für den Staub-Effekt vormerken (nur Anzeige, gedeckelt).
      if (FX.dust && effectActive() && FX.pending.length < 8) {
        FX.pending.push({
          x0: S.fp.x0, x1: S.fp.x1, z0: S.fp.z0, z1: S.fp.z1,
          y: S.blocks.length * S.cfg.block_h, perfect: landingPerfect,
        });
      }
      S.level++;
      updateHud();

      // Harte Obergrenze zuerst: auch eine Extra-Chance führt nicht über
      // max_blocks hinaus.
      if (S.level - 1 >= S.cfg.max_blocks) { endRun('tall'); return; }
      const wNow = S.fp[axis + '1'] - S.fp[axis + '0'];
      if (wNow < S.cfg.min_width) { endRun('narrow'); return; }

      S.side = -S.side;
      startBlock();
    }

    S.t++;
    S.frame++;
    // Dasselbe harte Limit wie im Server-Replay: Der Client darf nicht über
    // max_frames hinauslaufen, sonst wäre ein langer Turm nicht wertbar.
    if (S.cfg.max_frames > 0 && S.frame >= S.cfg.max_frames) {
      endRun('limit');
      return;
    }
  }

  // ---------------------------------------------------------------- Abschluss

  function endRun(reason) {
    if (S.phase !== 'running') return;
    S.phase = 'over';
    S.endReason = reason;

    const score = Math.max(0, S.level - 1);
    // Gäste führen ihren Bestwert lokal. Bei eingeloggten Nutzern kommt er
    // ausschließlich aus der serverseitigen Wertung – ein lokaler Rekord, der
    // nie gespeichert wurde, darf nicht angezeigt werden.
    if (P.isGuest && score > S.best) {
      S.best = score;
      try { localStorage.setItem(bestKey(), String(S.best)); } catch (e) { /* gesperrt */ }
    }
    updateHud();
    draw();
    if ((reason === 'miss' || reason === 'narrow') && showReviveOffer(reason)) return;
    finishRun(reason);
  }

  async function finishRun(reason) {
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
      awarded = await P.submitResult(S.token, { drops: S.drops, revives: S.revives });
      S.token = null;
      if (awarded) {
        // Der Server liefert die Bestwerte nach dem Speichern zurück – damit
        // erscheint auch ein Rekord, der auf einem anderen Gerät aufgestellt wurde.
        applyBests(awarded.bests);
      } else {
        note = 'Die Wertung konnte nicht gespeichert werden.';
      }
    }

    showResult(awarded, note, reason);
  }

  /**
   * Extra-Chance anbieten: einmal ab 25 und einmal ab 60 Blöcken.
   * Gibt true zurück, wenn das Angebot angezeigt wurde.
   */
  function showReviveOffer(reason) {
    // Extra-Chance gibt es nur im Boss-Modus.
    if (S.difficulty !== 'boss') return false;
    if (S.daily) return false;
    // Am Frame-Limit ist kein Platz mehr für eine Fortsetzung.
    if (S.cfg.max_frames > 0 && S.frame + 1 >= S.cfg.max_frames) return false;

    const score = Math.max(0, S.level - 1);
    // Gleiche Reihenfolge wie stack_consume_revive() in includes/stack.php:
    // Ab 60 gilt zuerst die 60er-Marke, auch wenn die 25er-Chance offen ist.
    let mark = 0;
    if (score >= 60 && !S.used60) mark = 60;
    else if (score >= 25 && !S.used25) mark = 25;
    if (!mark) return false;

    Result.show({
      mount: resultMount,
      gameKey: 'stack',
      difficulty: S.difficulty,
      daily: false,
      autoActions: false,
      dismissible: false,
      enterAction: true,
      kicker: 'Extra Chance',
      tone: 'neutral',
      title: 'Noch ein Versuch',
      subtitle: 'Du hast ' + score + ' Blöcke gestapelt.',
      note: 'Du startest wieder bei ' + score + ' Blöcken – mit einer neuen Plattform in voller Startgröße. Die Extra-Chance ab '
        + mark + ' Blöcken gilt einmal pro Runde.',
      stats: [
        { label: 'Blöcke', value: score },
        { label: 'Bestwert', value: S.best },
      ],
      actions: [
        { label: 'Weiter bei ' + score, variant: 'primary', onClick: function () { reviveRun(mark, reason); } },
        { label: 'Aufgeben', onClick: function () { finishRun(reason); } },
      ],
    });
    return true;
  }

  /** Nach der Extra-Chance weiterspielen: voller Block auf der nächsten Stufe. */
  function reviveRun(mark, reason) {
    if (S.phase !== 'over' || S.revives.length >= 2) return;
    if (S.difficulty !== 'boss') return;
    if (mark === 25) S.used25 = true;
    else if (mark === 60) S.used60 = true;
    else return;

    S.revives.push(S.frame);
    S.streak = 0;
    // Beim zu schmalen Turm wurde der Block bereits gezählt, aber die Seite
    // noch nicht gewechselt. Die Fortsetzung startet mit dem nächsten Block.
    if (reason === 'narrow') S.side = -S.side;
    // Die Plattform beginnt wieder in der Startgröße: Der neue Block ist so
    // breit wie der Grundblock, nicht so schmal wie der geschnittene Turm.
    resetFootprint();
    startBlock();
    S.t = 0;
    S.p = position(S.side, S.speed, 0, S.R);
    S.pendingDrop = false;
    S.frame++;   // Der Fehlwurf- oder Schmal-Frame wird nicht noch einmal simuliert.
    S.acc = 0;
    S.last = 0;
    S.phase = 'running';
    syncDiffButtons();
    draw();
  }

  function showResult(awarded, note, reason) {
    const titles = {
      miss: S.daily ? 'Tages-Challenge beendet' : 'Turm beendet',
      narrow: 'Turm zu schmal',
      tall: 'Turm gebaut',
      limit: 'Rundenlimit erreicht',
    };
    const boss = S.difficulty === 'boss';
    const expert = S.difficulty === 'expert';
    const score = Math.max(0, S.level - 1);
    const bossWon = boss && !!(awarded && awarded.won);
    const bossTargetReached = boss && S.bossTarget > 0 && score >= S.bossTarget;
    const title = boss
      ? (bossWon
          ? (S.bossElite > 0 && score >= S.bossElite ? 'Boss-Meister' : 'Boss bezwungen')
          : (bossTargetReached ? 'Boss-Ziel erreicht – nicht bestätigt' : 'Boss-Runde beendet'))
      : (expert && reason === 'tall'
          ? formatBlocks(S.cfg.max_blocks || 10000) + ' Blöcke – Limit erreicht'
          : (titles[reason] || 'Turm beendet'));
    const actions = [];
    if (S.daily) {
      // Tagesrangliste kommt als automatische Hauptaktion.
    } else {
      actions.push({ label: 'Neue Runde', variant: 'primary', onClick: toIdle });
    }

    Result.show({
      mount: resultMount,
      gameKey: 'stack',
      difficulty: S.difficulty,
      daily: S.daily,
      dailyRank: true,
      tone: boss ? (bossWon ? 'win' : 'neutral') : (reason === 'tall' ? 'win' : 'loss'),
      title: title,
      subtitle: 'Blöcke: ' + Math.max(0, S.level - 1) + (reason === 'limit' ? ' · Rundenlimit' : ''),
      stats: [
        { label: 'Blöcke', value: Math.max(0, S.level - 1) },
        ...(S.difficulty === 'boss' ? [
          { label: 'Boss-Ziel', value: S.bossTarget },
          { label: 'Meister ab', value: S.bossElite },
        ] : []),
        { label: 'Perfekt', value: S.perfect },
        { label: 'Wachstum', value: S.grows },
        { label: 'Bestwert', value: S.best },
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

  // ---------------------------------------------------------------- Daily & Stufe

  function syncDiffButtons() {
    const group = $('stack-diff');
    if (!group) return;
    const locked = S.daily || S.phase === 'running' || S.phase === 'starting';
    group.querySelectorAll('.diff-btn').forEach(function (b) {
      const on = b.getAttribute('data-diff') === S.difficulty;
      const permanentLock = b.hasAttribute('data-locked');
      b.classList.toggle('active', on && !permanentLock);
      b.setAttribute('aria-pressed', on && !permanentLock ? 'true' : 'false');
      b.disabled = locked || permanentLock;
      // Bei einem <a> wirkt disabled nicht – der gesperrte Shop-Link darf
      // während einer Runde trotzdem nicht navigieren.
      if (b.tagName === 'A') {
        b.style.pointerEvents = locked ? 'none' : '';
        b.setAttribute('aria-disabled', locked ? 'true' : 'false');
        if (locked) b.setAttribute('tabindex', '-1'); else b.removeAttribute('tabindex');
      }
    });
  }

  async function loadDailyMeta() {
    if (P.isGuest || !P.get) return null;
    let res = null;
    try {
      res = await P.get('/daily.php?game_key=stack');
    } catch (e) {
      return null;
    }
    if (!res || !res.ok) return null;
    S.dailyMeta = res;

    const banner = $('stack-daily-banner');
    if (banner) banner.hidden = !S.daily;

    const streak = $('stack-daily-streak');
    if (streak) streak.textContent = String((res.streak && res.streak.current) || 0);

    const cd = $('stack-daily-countdown');
    if (cd && Number.isFinite(Number(res.ends_in))) {
      cd.setAttribute('data-ends-in', String(res.ends_in));
    }
    return res.games && res.games[0] ? res.games[0] : null;
  }

  function showDailyNotice(message) {
    Result.show({
      mount: resultMount,
      gameKey: 'stack',
      difficulty: S.difficulty,
      daily: true,
      tone: 'neutral',
      kicker: 'Tages-Challenge',
      title: 'Tages-Challenge',
      subtitle: 'Heute für alle derselben Turm · ein Versuch pro Tag',
      note: message || 'Dein heutiger Versuch ist bereits gewertet.',
      actions: [{
        label: 'Normale Runde',
        onClick: function () { S.daily = false; toIdle(); },
      }],
      onClose: function () { S.daily = false; toIdle(); },
    });
  }

  // ---------------------------------------------------------------- Start

  async function startRun() {
    if (S.phase !== 'idle') return;

    S.phase = 'starting';
    $('stack-start').disabled = true;
    syncDiffButtons();

    let token = null;
    let seed = 0;
    let cfg = FALLBACK;

    if (!P.isGuest) {
      try {
        const res = await P.post('/stack-start.php', { difficulty: S.difficulty, daily: S.daily });
        if (res && res.ok && res.token) {
          token = res.token;
          seed = res.seed >>> 0;
          if (res.config) cfg = res.config;
          if (res.config && Number(res.config.boss_target) > 0) S.bossTarget = Number(res.config.boss_target);
          if (res.config && Number(res.config.boss_elite) > 0) S.bossElite = Number(res.config.boss_elite);
          if (res.difficulty) S.difficulty = res.difficulty;
          S.daily = !!res.daily;
          if (S.daily) { loadDailyMeta(); syncDiffButtons(); }
          applyBests(res.bests);
        } else if (res && res.error) {
          S.phase = 'idle';
          $('stack-start').disabled = false;
          syncDiffButtons();
          if (S.daily) showDailyNotice(res.error); else P.toast(res.error, 'error');
          return;
        }
      } catch (e) { /* ohne Session weiterspielen */ }
    }
    // Ein Boss- oder Experten-Lauf ohne serverseitige Session wäre nicht
    // wertbar und dürfte weder Punkte noch einen Erfolg auslösen.
    if (!token && (S.difficulty === 'boss' || S.difficulty === 'expert')) {
      S.phase = 'idle';
      $('stack-start').disabled = false;
      syncDiffButtons();
      P.toast(S.difficulty === 'boss'
        ? 'Der Boss-Modus braucht eine angemeldete, freigeschaltete Runde.'
        : 'Der Experten-Modus braucht eine angemeldete, freigeschaltete Runde.', 'error');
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

  function toIdle() {
    if (S.phase === 'running' || S.phase === 'starting') return;
    S.phase = 'idle';
    S.token = null;
    Result.hide();
    $('stack-start').disabled = false;
    resetRun();
    syncDiffButtons();
    draw();
  }

  // ---------------------------------------------------------------- Rendering

  const stage = root.querySelector('.stack-stage');

  function fitStage() {
    if (!stage) return;
    const head = Math.round(stage.getBoundingClientRect().top + window.scrollY) + 14;
    root.style.setProperty('--stack-head', head + 'px');
  }

  function fitCanvas() {
    fitStage();
    const dpr = Math.min(2, window.devicePixelRatio || 1);
    const w = Math.round(canvas.clientWidth || VW);
    const h = Math.round(canvas.clientHeight || VH);
    S.dpr = dpr;
    canvas.width = Math.round(w * dpr);
    canvas.height = Math.round(h * dpr);
    S.camValid = false;   // nach Größenwechsel neu verankern
    draw();
  }

  /** Sichtbarer Ausschnitt in virtuellen Einheiten (im Vollbild breiter). */
  function viewport() {
    const dpr = S.dpr || 1;
    const w = (canvas.width / dpr) || VW;
    const h = (canvas.height / dpr) || VH;
    const scale = Math.min(w / VW, h / VH) || 1;
    return { w: w / scale, h: h / scale, scale: scale, dpr: dpr };
  }

  function camera(view) {
    // Fester Maßstab: Nur die Bühnenbreite bestimmt den Zoom, nicht die
    // Turmhöhe. Maßgeblich ist die größtmögliche Plattform (grow_max), sonst
    // füllt der gewachsene Turm fast die ganze Bühne aus.
    const widest = Math.max(S.cfg.base_w || 1000, S.cfg.grow_max || 0);
    const towerW = widest * 2 * COS30;
    const fitWidth = (view.w * 0.76) / towerW;
    const s = Math.max(0.04, Math.min(BASE_SCALE, fitWidth));

    // Solange der Turm kurz ist, steht er auf dem Boden der Bühne. Wächst er
    // darüber hinaus, schiebt die Kamera ihn nach unten, sodass die oberen
    // Stufen unter der Kopfzeile bleiben (Verlauf bis 124 px, Schrift endet
    // bei rund 92 px). Der Anker liegt tiefer, weil die seitliche Ecke eines
    // heranfliegenden Blocks in der Isometrie deutlich über seiner Deckfläche
    // liegt – so bleibt auch der Anflug frei vom Text.
    const headY = Math.min(280, view.h * 0.45);
    const groundBaseY = view.h - 56 - 500 * s;
    const followBaseY = headY + (S.level + 1) * S.cfg.block_h * s;
    const target = Math.max(groundBaseY, followBaseY);

    if (!S.camValid || Math.abs(target - S.camBaseY) > 3 * S.cfg.block_h * s) {
      S.camBaseY = target;
      S.camValid = true;
    } else {
      // Kurz nachziehen statt springen – wirkt wie weiches Scrollen.
      S.camBaseY += (target - S.camBaseY) * 0.35;
    }

    return { s: s, baseY: S.camBaseY };
  }

  function project(x, y, z, cam, cx, cz) {
    return [
      S.centerX + ((x - cx) - (z - cz)) * COS30 * cam.s,
      // Vordere Ecken (größeres x/z) liegen tiefer auf dem Bildschirm.
      cam.baseY + ((x - cx) + (z - cz)) * SIN30 * cam.s - y * cam.s,
    ];
  }

  function path(points) {
    ctx.beginPath();
    ctx.moveTo(points[0][0], points[0][1]);
    for (let i = 1; i < points.length; i++) ctx.lineTo(points[i][0], points[i][1]);
    ctx.closePath();
  }

  function quad(points, fill) {
    path(points);
    ctx.fillStyle = fill;
    ctx.fill();
  }

  /** Pfeil am Bühnenrand, solange der Block außerhalb des Bildes ist. */
  function edgeMarker(view, dir, y, hue) {
    const h = 46;
    const w = 8;
    const cy = Math.max(150, Math.min(view.h - 70, y));
    const y0 = cy - h / 2;

    ctx.save();
    // Heller Balken mit dunkler Kante – lesbar auf Himmel und Block.
    ctx.fillStyle = 'hsl(' + hue + ' 90% 82%)';
    ctx.strokeStyle = 'rgba(4, 12, 32, .45)';
    ctx.lineWidth = 2;
    ctx.beginPath();
    ctx.rect(dir < 0 ? 0 : view.w - w, y0, w, h);
    ctx.fill();
    ctx.stroke();

    // Pfeil nach außen: dort ist der Block.
    ctx.beginPath();
    if (dir < 0) {
      ctx.moveTo(1, cy);
      ctx.lineTo(14, cy - 8);
      ctx.lineTo(14, cy + 8);
    } else {
      ctx.moveTo(view.w - 1, cy);
      ctx.lineTo(view.w - 14, cy - 8);
      ctx.lineTo(view.w - 14, cy + 8);
    }
    ctx.closePath();
    ctx.fillStyle = 'rgba(255, 255, 255, .92)';
    ctx.fill();
    ctx.restore();
  }

  function drawBlock(b, index, cam, cx, cz) {
    const y0 = index * S.cfg.block_h;
    const y1 = y0 + S.cfg.block_h;
    const hue = (Number(b.hue) + hueShift + 360) % 360;
    const sat1 = Math.round(48 * blockSat);
    const sat2 = Math.round(52 * blockSat);
    const sat3 = Math.round(62 * blockSat);

    // Linke Seite (z = z1)
    quad([
      project(b.x0, y0, b.z1, cam, cx, cz),
      project(b.x1, y0, b.z1, cam, cx, cz),
      project(b.x1, y1, b.z1, cam, cx, cz),
      project(b.x0, y1, b.z1, cam, cx, cz),
    ], 'hsl(' + hue + ' ' + sat1 + '% 32%)');

    // Rechte Seite (x = x1)
    quad([
      project(b.x1, y0, b.z0, cam, cx, cz),
      project(b.x1, y0, b.z1, cam, cx, cz),
      project(b.x1, y1, b.z1, cam, cx, cz),
      project(b.x1, y1, b.z0, cam, cx, cz),
    ], 'hsl(' + hue + ' ' + sat2 + '% 43%)');

    // Deckfläche
    quad([
      project(b.x0, y1, b.z0, cam, cx, cz),
      project(b.x1, y1, b.z0, cam, cx, cz),
      project(b.x1, y1, b.z1, cam, cx, cz),
      project(b.x0, y1, b.z1, cam, cx, cz),
    ], 'hsl(' + hue + ' ' + sat3 + '% 64%)');
  }

  function drawSky(view) {
    const cx0 = view.w / 2;
    const cy0 = view.h * 0.40;
    // Radius an die Höhe binden: Im Querformat/Vollbild bleibt der Verlauf
    // senkrecht gleich, sodass die Kopfzeile auf jeder Bühne lesbar bleibt.
    const radius = view.h * 0.85;

    const g = ctx.createRadialGradient(cx0, cy0, 10, cx0, cy0, radius);
    g.addColorStop(0, LOOKS.sky_inner);
    g.addColorStop(0.45, LOOKS.sky_mid);
    g.addColorStop(1, LOOKS.sky_outer);
    ctx.fillStyle = g;
    ctx.fillRect(0, 0, view.w, view.h);

    // Strahlenkranz – im Vollbild weiter, damit die ganze Fläche gefüllt ist.
    ctx.save();
    ctx.translate(cx0, cy0);
    ctx.rotate(S.time * 0.00004);
    ctx.fillStyle = 'rgba(255, 255, 255, .05)';
    const rays = 24;
    for (let i = 0; i < rays; i++) {
      const a = (i / rays) * Math.PI * 2;
      ctx.beginPath();
      ctx.moveTo(0, 0);
      ctx.arc(0, 0, radius * 1.8, a, a + (Math.PI * 2 / rays) * 0.55);
      ctx.closePath();
      ctx.fill();
    }
    ctx.restore();
  }

  function draw() {
    const view = viewport();
    ctx.setTransform(view.dpr * view.scale, 0, 0, view.dpr * view.scale, 0, 0);
    S.centerX = view.w / 2;

    drawSky(view);

    const cam = camera(view);
    const cx = (S.fp.x0 + S.fp.x1) / 2;
    const cz = (S.fp.z0 + S.fp.z1) / 2;

    // Schatten unter dem Grundblock
    if (S.blocks.length) {
      const b = S.blocks[0];
      ctx.globalAlpha = 0.26;
      quad([
        project(b.x0, 0, b.z0, cam, cx, cz),
        project(b.x1, 0, b.z0, cam, cx, cz),
        project(b.x1, 0, b.z1, cam, cx, cz),
        project(b.x0, 0, b.z1, cam, cx, cz),
      ], '#04122b');
      ctx.globalAlpha = 1;
    }

    for (let i = 0; i < S.blocks.length; i++) {
      drawBlock(S.blocks[i], i, cam, cx, cz);
    }

    // Schwebender Block
    const moving = { x0: S.fp.x0, x1: S.fp.x1, z0: S.fp.z0, z1: S.fp.z1, hue: S.hue };
    const half = Math.floor(S.width / 2);
    if (S.axis === 'x') {
      moving.x0 = S.p - half;
      moving.x1 = moving.x0 + S.width;
    } else {
      moving.z0 = S.p - half;
      moving.z1 = moving.z0 + S.width;
    }

    drawBlock(moving, S.level, cam, cx, cz);

    // Staub beim Aufsetzen: offene Landungen an die Auflagekante projizieren,
    // Teilchen altern lassen und über den Blöcken (unter der Vorschau) zeichnen.
    const effect = effectActive();
    if (effect && FX.dust) {
      const now = (typeof performance !== 'undefined' && typeof performance.now === 'function')
        ? performance.now() : Date.now();
      const dt = FX.lastDraw ? Math.max(0, Math.min(80, now - FX.lastDraw)) : 0;
      FX.lastDraw = now;
      const glow = LOOKS.effect_glow || '#fde68a';
      const core = LOOKS.effect_core || '#ffffff';
      for (let e = 0; e < FX.pending.length; e++) {
        const land = FX.pending[e];
        const spanX = land.x1 - land.x0;
        const spanZ = land.z1 - land.z0;
        const samples = land.perfect ? 8 : 5;
        const pts = [];
        for (let k = 0; k < samples; k++) {
          const t = samples === 1 ? 0.5 : k / (samples - 1);
          const front = k % 2 === 0;
          const sx = front ? land.x0 + spanX * t : land.x1;
          const sz = front ? land.z1 : land.z0 + spanZ * t;
          pts.push(project(sx, land.y, sz, cam, cx, cz));
        }
        const count = land.perfect ? (effect === 'gold' ? 12 : 10) : (effect === 'ember' ? 6 : 5);
        const speed = effect === 'ember' ? 58 : (effect === 'gold' ? 46 : 32);
        const ttl = effect === 'ember' ? 360 : (effect === 'gold' ? 450 : 430);
        const size = effect === 'ember' ? 2.0 : (effect === 'gold' ? 2.8 : 2.6);
        for (let c = 0; c < count; c++) {
          const pt = pts[c % pts.length];
          FX.dust.spawn(pt[0], pt[1], {
            ttl: ttl, speed: speed, spread: land.perfect ? 16 : 10,
            lift: 8, size: size, gravity: 62,
          });
        }
      }
      FX.pending.length = 0;
      FX.dust.step(dt);
      FX.dust.draw(ctx, { glow: glow, core: core, alpha: effect === 'ember' ? 0.5 : 0.45 });
      if (FX.dust.size() > 0 && FX.applied !== effect) {
        window.GameEffects.markApplied(root, effect);
        FX.applied = effect;
      }
    } else {
      if (FX.dust) FX.dust.clear();
      FX.pending.length = 0;
      FX.lastDraw = 0;
      if (FX.applied !== '') {
        if (window.GameEffects) window.GameEffects.markApplied(root, '');
        FX.applied = '';
      }
    }

    // Landevorschau: derselbe Fußabdruck auf der Deckfläche des Turms.
    // Sie zeigt, wo der Block landen würde, und wird weiß, sobald der
    // Treffer perfekt wäre – so ist der Zeitpunkt abschätzbar. Sie wird
    // über den Block gelegt, sonst verdeckt er sie fast vollständig, und
    // nur gezeichnet, solange er den Turm überhaupt trifft.
    if (S.blocks.length && S.phase !== 'over') {
      const yTop = S.blocks.length * S.cfg.block_h;
      const ax = S.axis;
      const lo = S.fp[ax + '0'];
      const hi = S.fp[ax + '1'];
      const w = hi - lo;
      const bLo = ax === 'x' ? moving.x0 : moving.z0;
      const ov = Math.min(hi, bLo + S.width) - Math.max(lo, bLo);
      const perfectNow = ov > 0 && ov >= w - S.tol;

      const pts = [
        project(moving.x0, yTop, moving.z0, cam, cx, cz),
        project(moving.x1, yTop, moving.z0, cam, cx, cz),
        project(moving.x1, yTop, moving.z1, cam, cx, cz),
        project(moving.x0, yTop, moving.z1, cam, cx, cz),
      ];

      // Nur in Reichweite des Turms zeichnen – sonst schwebt schon im
      // Startbild ein Rahmen weit neben dem Turm.
      if (ov > 0) {
        path(pts);
        ctx.fillStyle = perfectNow ? 'rgba(255, 255, 255, .42)' : 'rgba(255, 255, 255, .10)';
        ctx.fill();

        // Gestrichelt: liest sich als Projektion auf die Deckfläche, nicht
        // als zweiter Block. Bei perfekter Lage durchgezogen und mit Glühen.
        ctx.lineWidth = perfectNow ? 3 : 2;
        ctx.strokeStyle = perfectNow ? 'rgba(255, 255, 255, .95)' : 'rgba(255, 255, 255, .8)';
        ctx.setLineDash(perfectNow ? [] : [8, 6]);
        if (perfectNow) {
          ctx.shadowColor = 'rgba(255, 255, 255, .9)';
          ctx.shadowBlur = 12;
        }
        ctx.stroke();
        ctx.setLineDash([]);
        ctx.shadowBlur = 0;
      }

      // Mittelpunkt außerhalb des Bildes: Pfeil am Rand gegen blindes Tippen.
      if (S.phase === 'running') {
        let midX = 0, midY = 0;
        for (let i = 0; i < pts.length; i++) {
          midX += pts[i][0] / pts.length;
          midY += pts[i][1] / pts.length;
        }
        if (midX < 0 || midX > view.w) {
          edgeMarker(view, midX < 0 ? -1 : 1, midY, S.hue);
        }
      }
    }

    // Perfekter Treffer: kurzer weißer Blitz auf der Deckfläche
    if (S.flash > 0 && S.blocks.length > 1) {
      const b = S.blocks[S.blocks.length - 1];
      const y = S.blocks.length * S.cfg.block_h;
      ctx.globalAlpha = Math.min(0.6, (S.flash / 20) * 0.6);
      quad([
        project(b.x0, y, b.z0, cam, cx, cz),
        project(b.x1, y, b.z0, cam, cx, cz),
        project(b.x1, y, b.z1, cam, cx, cz),
        project(b.x0, y, b.z1, cam, cx, cz),
      ], '#ffffff');
      ctx.globalAlpha = 1;
    }

    // Punktestand – mit dunklem Verlauf, damit er auch über einem hohen
    // Turm lesbar bleibt.
    const shade = ctx.createLinearGradient(0, 0, 0, 124);
    shade.addColorStop(0, 'rgba(3, 10, 30, .62)');
    shade.addColorStop(1, 'rgba(3, 10, 30, 0)');
    ctx.fillStyle = shade;
    ctx.fillRect(0, 0, view.w, 124);

    // Dunkler Schatten hält die weiße Schrift auch auf hellen Himmeln lesbar.
    ctx.save();
    ctx.textAlign = 'center';
    ctx.shadowColor = 'rgba(3, 10, 30, .75)';
    ctx.shadowBlur = 4;
    ctx.shadowOffsetY = 1;
    ctx.fillStyle = 'rgba(255, 255, 255, .94)';
    ctx.font = '600 15px Inter, system-ui, sans-serif';
    ctx.fillText('Dein Turm', view.w / 2, 44);
    ctx.fillStyle = '#ffffff';
    ctx.font = '800 42px Manrope, Inter, sans-serif';
    ctx.fillText(String(Math.max(0, S.level - 1)), view.w / 2, 88);

    // Serie bis zur nächsten Plattform-Vergrößerung
    const growNeed = S.cfg.grow_streak || 0;
    if (growNeed > 0 && S.streak > 0 && (S.phase === 'running' || S.phase === 'starting')) {
      ctx.fillStyle = 'rgba(255, 255, 255, .95)';
      ctx.font = '600 14px Inter, system-ui, sans-serif';
      ctx.fillText('Serie ' + S.streak + '/' + growNeed + ' · Plattform wächst', view.w / 2, 112);
    }

    ctx.restore();

    // Kurzer Hinweis, wenn die Plattform tatsächlich größer geworden ist.
    // Der dunkle Kasten hält die grüne Schrift auch auf hellen Himmeln lesbar.
    if (S.growMsg > 0) {
      ctx.save();
      ctx.globalAlpha = Math.min(1, S.growMsg / 30);
      ctx.textAlign = 'center';
      ctx.fillStyle = 'rgba(4, 12, 32, .55)';
      ctx.fillRect(view.w / 2 - 100, 126, 200, 30);
      ctx.fillStyle = '#86efac';
      ctx.font = '800 17px Inter, system-ui, sans-serif';
      ctx.fillText('Plattform größer', view.w / 2, 146);
      ctx.restore();
    }

    if (S.phase === 'idle' || S.phase === 'starting') {
      // Im freien Himmel über dem Grundblock, damit der Turm sichtbar bleibt.
      const hintY = 112;
      ctx.save();
      ctx.textAlign = 'center';
      ctx.fillStyle = 'rgba(4, 12, 32, .55)';
      ctx.fillRect(view.w / 2 - 130, hintY, 260, 76);
      ctx.fillStyle = '#ffffff';
      ctx.font = '700 18px Inter, sans-serif';
      ctx.fillText('Tippen zum Stapeln', view.w / 2, hintY + 34);
      ctx.fillStyle = 'rgba(255, 255, 255, .75)';
      ctx.font = '500 14px Inter, sans-serif';
      ctx.fillText('startet den Turm', view.w / 2, hintY + 56);
      ctx.restore();
    }
  }

  // ---------------------------------------------------------------- Vollbild

  const fullBtn = $('stack-full');
  const fsExit = $('stack-fs-exit');
  let fsFallback = false;
  let fsWanted = false;

  function fsActive() {
    return !!stage && (document.fullscreenElement === stage || stage.classList.contains('stack-fs'));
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
    stage.classList.toggle('stack-fs', active);
    document.documentElement.classList.toggle('stack-fs-open', active);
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
    if (stage.classList.contains('stack-fs') && !document.fullscreenElement) {
      e.preventDefault();
      exitFullscreen();
    }
  });

  // ---------------------------------------------------------------- Loop

  function loop(now) {
    requestAnimationFrame(loop);
    S.time++;

    if (S.phase === 'running') {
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
    } else {
      S.last = 0;
      S.acc = 0;
    }

    if (S.flash > 0) S.flash--;
    if (S.growMsg > 0) S.growMsg--;
    if (drawEnabled) draw();
  }

  // ---------------------------------------------------------------- Eingabe

  function tap() {
    if (S.phase === 'idle') { startRun(); return; }
    if (S.phase === 'running') S.pendingDrop = true;
  }

  canvas.addEventListener('pointerdown', function (e) {
    e.preventDefault();
    tap();
  });

  $('stack-start').addEventListener('click', startRun);

  document.addEventListener('keydown', function (e) {
    if (Result.isOpen()) return;
    if (e.ctrlKey || e.metaKey || e.altKey) return;
    const key = e.key;
    if (key !== ' ' && key !== 'Spacebar' && key !== 'ArrowUp' && key !== 'w' && key !== 'W') return;
    const tag = (e.target.tagName || '').toLowerCase();
    if (tag === 'input' || tag === 'textarea' || tag === 'select') return;
    e.preventDefault();
    tap();
  });

  document.addEventListener('visibilitychange', function () {
    if (document.hidden) {
      S.last = 0;
      S.acc = 0;
    }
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

  const diffGroup = $('stack-diff');
  if (diffGroup) {
    diffGroup.addEventListener('click', function (ev) {
      const btn = ev.target.closest('.diff-btn');
      if (!btn) return;
      // Dauerhaft gesperrte Stufen (z. B. Experte ohne Freischaltung) lösen
      // nichts aus – auch wenn syncDiffButtons() sie nicht deaktivieren würde.
      if (btn.hasAttribute('data-locked')) return;
      // Der gesperrte Shop-Link bleibt auch per Tastatur inert.
      if (btn.tagName === 'A') {
        if (S.daily || S.phase === 'running' || S.phase === 'starting') ev.preventDefault();
        return;
      }
      if (btn.disabled) return;
      const nextDiff = btn.getAttribute('data-diff');
      if (!nextDiff) return;
      S.difficulty = nextDiff;
      loadBest();
      updateHud();
      syncDiffButtons();
    });
  }

  S.daily = !P.isGuest && new URLSearchParams(location.search).get('daily') === '1';
  // Direktlink aus der Rangliste (?difficulty=hard) übernimmt die Stufe.
  // Experte nur, wenn der Server die Freischaltung bestätigt hat.
  if (!S.daily) {
    const allowedDiffs = expertUnlocked ? ['easy', 'medium', 'hard', 'expert'] : ['easy', 'medium', 'hard'];
    S.difficulty = P.difficultyFromUrl(allowedDiffs, S.difficulty);
  }
  const bossStart = !S.daily && new URLSearchParams(location.search).get('boss') === '1'
    && root.querySelector('#stack-diff .diff-btn[data-diff="boss"]') !== null;
  if (bossStart) S.difficulty = 'boss';
  syncDiffButtons();
  if (S.daily) loadDailyMeta();

  resetRun();
  fitCanvas();
  requestAnimationFrame(loop);
})();
