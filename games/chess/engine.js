/**
 * NEXUS Arcade – Stockfish-Anbindung (Browser-Worker)
 * ============================================================================
 * Nutzt die lokal mitgelieferte, single-threaded Stockfish-WASM-Engine
 * (engine/stockfish.js + engine/stockfish.wasm, GPLv3 – siehe engine/COPYING.txt).
 *
 * Kein COOP/COEP nötig, kein Server-Binary, keine externen Requests.
 * Fällt die Engine aus (z. B. WASM blockiert), übernimmt ein einfacher
 * eingebauter Bot aus chess-core.js – das Spiel bleibt immer spielbar.
 */
(function (global) {
  'use strict';

  const C = global.ChessCore;

  // Cache-Buster für den Worker: die Version steht im <meta>-Tag der Seite
  // (asset_version()). Ohne sie würde der Service Worker eine alte Engine
  // ausliefern, weil der Worker-Request keine eigene Versionierung hat.
  const WORKER_URL = (function () {
    const meta = document.querySelector('meta[name="asset-version"]');
    const ver = meta && meta.content ? '?v=' + encodeURIComponent(meta.content) : '';
    return 'engine/stockfish.js' + ver;
  })();
  const HARD_TIMEOUT_MS = 10000;
  const FIRST_PING_MS = 1200;     // erst nach der WASM-Initialisierung fragen
  const PING_EVERY_MS = 1400;
  const INIT_DEADLINE_MS = 12000;

  const state = {
    worker: null,
    loading: null,
    ready: false,
    unavailable: false,
    pending: null,        // { resolve, reject, best, score, timer }
    lastScore: null,
    queue: Promise.resolve(),
    configuredElo: null,
  };

  function clamp(v, min, max) { return Math.max(min, Math.min(max, v)); }

  /** Stärke-Profil aus einer Ziel-Elo berechnen. */
  function profileForElo(elo) {
    const target = clamp(Math.round(elo || 1200), 500, 2850);
    if (target >= 1350) {
      // Stockfish kann ab 1350 selbst begrenzen; Tiefe zusätzlich deckeln,
      // damit die Antwort schnell bleibt.
      const depth = clamp(Math.round(4 + (target - 1350) / 130), 4, 14);
      return {
        elo: target,
        limitStrength: true,
        skill: 20,
        depth,
        movetime: target >= 2000 ? 1100 : 800,
        blunder: 0,
      };
    }
    // Unter 1350: Skill-Level + flache Tiefe + gelegentliche Zufallszüge
    return {
      elo: target,
      limitStrength: false,
      skill: clamp(Math.round((target - 500) / 110), 0, 7),
      depth: target < 900 ? 1 : 2,
      movetime: 300,
      blunder: clamp((1350 - target) / 1350 * 0.55, 0.05, 0.5),
    };
  }

  function post(cmd) {
    if (!state.worker) return;
    try { state.worker.postMessage(cmd); } catch (e) { /* Worker weg */ }
  }

  function fail(reason) {
    state.unavailable = true;
    state.ready = false;
    if (state.pending) {
      const p = state.pending;
      state.pending = null;
      clearTimeout(p.timer);
      p.resolve({ best: null, score: null, fallback: true, reason: reason });
    }
  }

  function handleMessage(raw) {
    let line = raw;
    if (raw && typeof raw === 'object') line = raw.data !== undefined ? raw.data : String(raw);
    if (typeof line !== 'string') return;
    line = line.trim();

    if (line === 'uciok' || line === 'readyok') {
      // Wichtig: KEINE setoption-Befehle hier. Der mitgelieferte
      // Single-Thread-WASM-Build bleibt nach "Threads"/"Hash" stumm.
      state.ready = true;
      return;
    }

    if (line.indexOf('info ') === 0 && line.indexOf(' score ') !== -1) {
      const cp = line.match(/\bscore cp (-?\d+)/);
      const mate = line.match(/\bscore mate (-?\d+)/);
      if (cp) state.lastScore = parseInt(cp[1], 10);
      else if (mate) {
        const n = parseInt(mate[1], 10);
        state.lastScore = n === 0 ? 0 : (n > 0 ? 30000 - n : -30000 - n);
      }
      return;
    }

    if (line.indexOf('bestmove') === 0) {
      const p = state.pending;
      if (!p) return;
      state.pending = null;
      clearTimeout(p.timer);
      const m = line.match(/^bestmove\s+(\S+)/);
      p.resolve({ best: m ? m[1] : null, score: state.lastScore });
    }
  }

  function init() {
    if (state.ready) return Promise.resolve(true);
    if (state.loading) return state.loading;

    state.loading = new Promise(function (resolve) {
      if (typeof Worker === 'undefined') {
        state.unavailable = true;
        state.loading = null;
        resolve(false);
        return;
      }
      if (!state.worker) {
        let worker;
        try {
          worker = new Worker(WORKER_URL);
        } catch (e) {
          state.unavailable = true;
          state.loading = null;
          resolve(false);
          return;
        }
        state.worker = worker;
        worker.onmessage = function (ev) { handleMessage(ev.data); };
        worker.onerror = function () {
          state.unavailable = true;
          fail('worker-error');
          if (typeof state._settle === 'function') {
            state._settle(false);
          } else {
            state.loading = null;
          }
        };
      }

      let settled = false;
      let retryTimer = null;
      let deadlineTimer = null;

      const finish = function (ok) {
        if (settled) return;
        settled = true;
        if (retryTimer) clearInterval(retryTimer);
        if (deadlineTimer) clearTimeout(deadlineTimer);
        state._settle = null;
        state.loading = null;   // Fehlversuche dürfen erneut probieren
        resolve(ok);
      };
      state._settle = finish;

      // Nur ein Kommando pro Durchlauf: mehrere gleichzeitig eingereihte
      // UCI-Befehle bringen den gebündelten Wrapper durcheinander. Der erste
      // "uci"-Ping kommt bewusst verzögert, weil der WASM-Wrapper Befehle
      // verwirft, die während seiner Initialisierung ankommen.
      const ping = function () {
        if (!state.ready) post('uci');
      };
      const startedAt = Date.now();
      let lastPing = 0;
      retryTimer = setInterval(function () {
        if (state.ready) { finish(true); return; }
        const now = Date.now();
        const wait = lastPing === 0 ? FIRST_PING_MS : PING_EVERY_MS;
        if (now - (lastPing || startedAt) >= wait) {
          lastPing = now;
          ping();
        }
      }, 200);
      deadlineTimer = setTimeout(function () {
        // Toter Worker: aufräumen, damit ein neuer Versuch frisch startet.
        const ok = state.ready;
        if (!ok) destroy();
        finish(ok);
      }, INIT_DEADLINE_MS);
    });

    return state.loading;
  }

  /** Stärke setzen (nur wenn sich etwas geändert hat). */
  function configure(profile) {
    if (state.configuredElo === profile.elo) return;
    post('setoption name Skill Level value ' + profile.skill);
    if (profile.limitStrength) {
      post('setoption name UCI_LimitStrength value true');
      post('setoption name UCI_Elo value ' + profile.elo);
    } else {
      post('setoption name UCI_LimitStrength value false');
    }
    state.configuredElo = profile.elo;
  }

  /** Wartet auf "bestmove" für das zuletzt gesendete "go". */
  function waitBestmove() {
    return new Promise(function (resolve) {
      const timer = setTimeout(function () {
        if (state.pending) {
          state.pending = null;
          destroy();
          resolve({ best: null, score: state.lastScore, fallback: true, reason: 'timeout' });
        }
      }, HARD_TIMEOUT_MS);
      state.pending = { resolve: resolve, timer: timer };
    });
  }

  function parseUciMove(uci) {
    if (!uci || uci.length < 4) return null;
    const from = C.squareIndex(uci.slice(0, 2));
    const to = C.squareIndex(uci.slice(2, 4));
    if (from < 0 || to < 0) return null;
    const promo = uci.length > 4 ? uci[4].toUpperCase() : null;
    return { from: from, to: to, promo: promo };
  }

  /** Besten Zug für eine FEN-Stellung ermitteln. */
  function bestMove(fen, elo) {
    const profile = profileForElo(elo);
    const task = state.queue.then(async function () {
      // Sehr schwache Stufen patzen absichtlich (menschlicher wirkende Gegner)
      if (profile.blunder > 0 && Math.random() < profile.blunder) {
        const pos = C.parseFen(fen);
        const moves = C.generateMoves(pos);
        if (moves.length) return { move: moves[Math.floor(Math.random() * moves.length)], score: null, engine: false };
      }

      let ok = await init();
      if (!ok && !state.unavailable) {
        // Einmaliger Neuversuch mit frischem Worker (kalter WASM-Start)
        destroy();
        ok = await init();
      }
      if (!ok || state.unavailable) {
        return { move: C.fallbackBestMove(C.parseFen(fen), profile.elo), score: null, engine: false };
      }

      configure(profile);
      post('position fen ' + fen);
      state.lastScore = null;
      const wait = waitBestmove();
      post('go depth ' + profile.depth + ' movetime ' + profile.movetime);
      const res = await wait;
      const parsed = parseUciMove(res.best);
      if (!parsed) {
        return { move: C.fallbackBestMove(C.parseFen(fen), profile.elo), score: res.score, engine: false };
      }
      const legal = C.generateMoves(C.parseFen(fen)).some(function (m) {
        return m.from === parsed.from && m.to === parsed.to;
      });
      if (!legal) {
        return { move: C.fallbackBestMove(C.parseFen(fen), profile.elo), score: res.score, engine: false };
      }
      return { move: parsed, score: res.score, engine: true };
    });
    // Queue darf nie dauerhaft blockieren
    state.queue = task.catch(function () {});
    return task;
  }

  /** Stellungsbewertung (Sicht der am Zug befindlichen Seite, Centipawns). */
  function evaluate(fen, depth) {
    const task = state.queue.then(async function () {
      const ok = await init();
      if (!ok || state.unavailable) return null;
      configure(profileForElo(1400));
      post('position fen ' + fen);
      state.lastScore = null;
      const wait = waitBestmove();
      post('go depth ' + (depth || 10) + ' movetime 900');
      const res = await wait;
      return res.score;
    });
    state.queue = task.catch(function () {});
    return task;
  }

  function destroy() {
    if (state.worker) {
      try { state.worker.terminate(); } catch (e) { /* ignore */ }
      state.worker = null;
    }
    state.ready = false;
    state.loading = null;
    state.configuredElo = null;
  }

  global.ChessEngine = {
    init: init,
    bestMove: bestMove,
    evaluate: evaluate,
    profileForElo: profileForElo,
    isAvailable: function () { return state.ready && !state.unavailable; },
    destroy: destroy,
  };
})(typeof window !== 'undefined' ? window : globalThis);
