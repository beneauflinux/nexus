/**
 * NEXUS Arcade – Pong Engine
 * ============================================================================
 * Deterministische Simulation, bit-identisch zu includes/pong.php.
 * Einheiten: 1/1000 logisches Pixel, 120 feste Ticks pro Sekunde.
 * Spielfeld 960 × 540 logische Pixel (16:9).
 *
 * Zwei-Spieler-Vorbereitung: replay() nimmt Eingaben für beide Seiten
 * entgegen. mode='ai' steuert rechts per KI; mode='local'/'online' nutzen
 * rechte Eingaben. Die aktuelle Oberfläche nutzt mode='ai'.
 */
(function (root, factory) {
  if (typeof module === 'object' && module.exports) {
    module.exports = factory();
  } else {
    root.PongEngine = factory();
  }
})(typeof globalThis !== 'undefined' ? globalThis : this, function () {
  'use strict';

  const TICK_RATE = 120;
  const WIDTH = 960000;
  const HEIGHT = 540000;
  const SCALE = 1000;
  const BALL_R = 7000;
  const PADDLE_W = 14000;
  const PADDLE_H = 96000;
  const LEFT_X = 30000;
  const RIGHT_X = 930000;
  const LEFT_FACE = 37000;
  const RIGHT_FACE = 923000;
  const PADDLE_MIN_Y = 48000;
  const PADDLE_MAX_Y = 492000;
  const PLAYER_SPEED = 7200;
  const MAX_TICKS = 43200;
  const MAX_INPUTS = 50000;
  const RALLY_FLAG = 15;

  const DIFFICULTIES = {
    easy: {
      label: 'Leicht', ai_speed: 3600, ai_reaction: 24, ai_error: 160000,
      ai_predict: false, base_speed: 3600, target_goals: 7,
    },
    medium: {
      label: 'Mittel', ai_speed: 4600, ai_reaction: 16, ai_error: 110000,
      ai_predict: true, base_speed: 4200, target_goals: 7,
    },
    hard: {
      label: 'Schwer', ai_speed: 5600, ai_reaction: 10, ai_error: 85000,
      ai_predict: true, base_speed: 4800, target_goals: 7,
    },
    boss: {
      label: 'Boss', ai_speed: 6600, ai_reaction: 6, ai_error: 65000,
      ai_predict: true, base_speed: 5400, target_goals: 11,
    },
  };

  const ANGLES = [
    [866, 500, -1],
    [966, 259, -1],
    [1000, 0, 0],
    [966, 259, 1],
    [866, 500, 1],
  ];

  function config(difficulty, mode) {
    const d = difficulty && DIFFICULTIES[difficulty] ? difficulty : 'medium';
    const m = (mode === 'local' || mode === 'online') ? mode : 'ai';
    const g = DIFFICULTIES[d];
    const isBoss = d === 'boss';
    return {
      mode: m,
      difficulty: d,
      tick_rate: TICK_RATE,
      width: 960,
      height: 540,
      scale: SCALE,
      ball_r: BALL_R,
      paddle_w: PADDLE_W,
      paddle_h: PADDLE_H,
      left_x: LEFT_X,
      right_x: RIGHT_X,
      left_face: LEFT_FACE,
      right_face: RIGHT_FACE,
      player_speed: PLAYER_SPEED,
      ai_speed: g.ai_speed,
      ai_reaction: g.ai_reaction,
      ai_error: g.ai_error,
      ai_predict: g.ai_predict,
      base_speed: g.base_speed,
      speed_step: 180,
      point_step: 120,
      max_speed: 9000,
      target_goals: g.target_goals,
      max_ticks: MAX_TICKS,
      max_inputs: MAX_INPUTS,
      boss: isBoss,
      boss_target: isBoss ? g.target_goals : 0,
      boss_elite: isBoss ? 1 : 0,
      rally_flag: RALLY_FLAG,
    };
  }

  /** mulberry32 – MUSS bit-identisch zu rng2048_next() in PHP sein. */
  function createRng(state) {
    let a = state | 0;
    return {
      next: function () {
        a = (a + 0x6D2B79F5) | 0;
        let t = Math.imul(a ^ (a >>> 15), 1 | a);
        t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
        return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
      },
      state: function () { return a >>> 0; },
    };
  }

  function clampPaddle(y) {
    return Math.max(PADDLE_MIN_Y, Math.min(PADDLE_MAX_Y, y));
  }

  function movePaddle(y, target, speed) {
    if (y < target) return Math.min(target, y + speed);
    if (y > target) return Math.max(target, y - speed);
    return y;
  }

  function predictY(y, vy, ticks, r, h) {
    const minY = r;
    const maxY = h - r;
    const span = maxY - minY;
    if (span <= 0) return minY;
    if (vy === 0) return Math.max(minY, Math.min(maxY, y));
    const position = y + vy * ticks;
    const period = 2 * span;
    const rel = position - minY;
    let mod = rel % period;
    if (mod < 0) mod += period;
    if (mod > span) mod = period - mod;
    return minY + mod;
  }

  function serve(s, rng, cfg) {
    const speed = Math.min(cfg.max_speed, cfg.base_speed + cfg.point_step * s.total_points);
    const r1 = rng.next();
    const dirX = r1 < 0.5 ? -1 : 1;
    const r2 = rng.next();
    const zone = 1 + Math.floor(r2 * 3);
    const r3 = rng.next();
    const err = cfg.ai_error;
    s.ai_error = Math.floor(r3 * (2 * err + 1)) - err;

    const angle = ANGLES[zone];
    const fx = angle[0], fy = angle[1], sign = angle[2];
    s.speed = speed;
    s.vx = dirX * Math.trunc(speed * fx / 1000);
    s.vy = sign * Math.trunc(speed * fy / 1000);
    s.ball_x = Math.trunc(WIDTH / 2);
    s.ball_y = Math.trunc(HEIGHT / 2);
    s.rally_hits = 0;
    s.ai_timer = 0;
    s.serve_count += 1;
  }

  function bounce(s, rng, cfg, side, paddleY) {
    s.speed = Math.min(cfg.max_speed, s.speed + cfg.speed_step);
    const half = Math.trunc(PADDLE_H / 2);
    let offset = s.ball_y - paddleY;
    if (offset < -half) offset = -half;
    if (offset > half) offset = half;

    let zone;
    if (offset < -Math.trunc(half * 3 / 4)) zone = 0;
    else if (offset < -Math.trunc(half / 4)) zone = 1;
    else if (offset <= Math.trunc(half / 4)) zone = 2;
    else if (offset <= Math.trunc(half * 3 / 4)) zone = 3;
    else zone = 4;

    const angle = ANGLES[zone];
    const fx = angle[0], fy = angle[1], sign = angle[2];
    const dirX = side === 'left' ? 1 : -1;
    s.vx = dirX * Math.trunc(s.speed * fx / 1000);
    s.vy = sign * Math.trunc(s.speed * fy / 1000);

    s.rally_hits += 1;
    s.hits += 1;
    if (s.rally_hits > s.max_rally) s.max_rally = s.rally_hits;

    const r = rng.next();
    const err = cfg.ai_error;
    s.ai_error = Math.floor(r * (2 * err + 1)) - err;
    s.ai_timer = cfg.ai_reaction;
  }

  function initState(rng, cfg) {
    const s = {
      left_y: Math.trunc(HEIGHT / 2),
      right_y: Math.trunc(HEIGHT / 2),
      left_target: Math.trunc(HEIGHT / 2),
      right_target: Math.trunc(HEIGHT / 2),
      ball_x: Math.trunc(WIDTH / 2),
      ball_y: Math.trunc(HEIGHT / 2),
      vx: 0, vy: 0, speed: 0,
      score_left: 0, score_right: 0,
      total_points: 0,
      rally_hits: 0, max_rally: 0, hits: 0,
      ai_error: 0, ai_timer: 0,
      serve_count: 0,
      done: false, winner: null,
    };
    serve(s, rng, cfg);
    return s;
  }

  function step(s, rng, cfg, mode) {
    s.left_y = movePaddle(s.left_y, s.left_target, cfg.player_speed);

    if (mode === 'ai') {
      if (s.ai_timer <= 0) {
        let target = Math.trunc(HEIGHT / 2);
        if (s.vx > 0) {
          if (cfg.ai_predict) {
            const dist = RIGHT_FACE - BALL_R - s.ball_x;
            const ticks = dist > 0 ? Math.trunc(dist / s.vx) : 0;
            target = predictY(s.ball_y, s.vy, ticks, BALL_R, HEIGHT);
          } else {
            target = s.ball_y;
          }
          target += s.ai_error;
        }
        s.right_target = clampPaddle(target);
        s.ai_timer = cfg.ai_reaction;
      } else {
        s.ai_timer -= 1;
      }
      s.right_y = movePaddle(s.right_y, s.right_target, cfg.ai_speed);
    } else {
      s.right_y = movePaddle(s.right_y, s.right_target, cfg.player_speed);
    }

    const oldX = s.ball_x;
    s.ball_x = oldX + s.vx;
    const half = Math.trunc(PADDLE_H / 2);
    if (s.vx < 0) {
      if (oldX - BALL_R >= LEFT_FACE
          && s.ball_x - BALL_R <= LEFT_FACE
          && Math.abs(s.ball_y - s.left_y) <= half + BALL_R) {
        s.ball_x = LEFT_FACE + BALL_R;
        bounce(s, rng, cfg, 'left', s.left_y);
      }
    } else if (s.vx > 0) {
      if (oldX + BALL_R <= RIGHT_FACE
          && s.ball_x + BALL_R >= RIGHT_FACE
          && Math.abs(s.ball_y - s.right_y) <= half + BALL_R) {
        s.ball_x = RIGHT_FACE - BALL_R;
        bounce(s, rng, cfg, 'right', s.right_y);
      }
    }

    s.ball_y = s.ball_y + s.vy;
    if (s.ball_y - BALL_R < 0) {
      s.ball_y = 2 * BALL_R - s.ball_y;
      s.vy = -s.vy;
    }
    if (s.ball_y + BALL_R > HEIGHT) {
      s.ball_y = 2 * (HEIGHT - BALL_R) - s.ball_y;
      s.vy = -s.vy;
    }

    if (s.ball_x + BALL_R < 0) {
      s.score_right += 1;
      s.total_points += 1;
      if (s.score_right >= cfg.target_goals) {
        s.done = true;
        s.winner = 'right';
      } else {
        serve(s, rng, cfg);
      }
    } else if (s.ball_x - BALL_R > WIDTH) {
      s.score_left += 1;
      s.total_points += 1;
      if (s.score_left >= cfg.target_goals) {
        s.done = true;
        s.winner = 'left';
      } else {
        serve(s, rng, cfg);
      }
    }
  }

  function intValue(value) {
    if (typeof value === 'number' && Number.isFinite(value) && Math.floor(value) === value) return value;
    if (typeof value === 'string' && /^-?\d+$/.test(value)) return parseInt(value, 10);
    return null;
  }

  function validateInputs(raw, cfg) {
    if (!Array.isArray(raw)) return { ok: false, error: 'Eingaben fehlen – Ergebnis nicht prüfbar.', inputs: [] };
    if (raw.length > cfg.max_inputs) return { ok: false, error: 'Zu viele Eingaben.', inputs: [] };
    const inputs = [];
    let prev = -1;
    for (let i = 0; i < raw.length; i++) {
      const item = raw[i];
      if (!item || typeof item !== 'object' || Array.isArray(item)) {
        return { ok: false, error: 'Ungültige Eingaben.', inputs: [] };
      }
      const tick = intValue(item.tick);
      const y = intValue(item.y);
      if (tick === null || y === null) return { ok: false, error: 'Ungültige Eingaben.', inputs: [] };
      if (tick < 0 || tick >= cfg.max_ticks) return { ok: false, error: 'Eingabe liegt außerhalb der Runde.', inputs: [] };
      if (tick <= prev) return { ok: false, error: 'Eingaben sind nicht aufsteigend.', inputs: [] };
      if (y < 0 || y > HEIGHT) return { ok: false, error: 'Schlägerposition liegt außerhalb des Feldes.', inputs: [] };
      inputs.push({ tick: tick, y: y });
      prev = tick;
    }
    return { ok: true, error: '', inputs: inputs };
  }

  function replay(seed, inputs, difficulty, mode, rightInputs) {
    const d = difficulty && DIFFICULTIES[difficulty] ? difficulty : 'medium';
    const m = (mode === 'local' || mode === 'online') ? mode : 'ai';
    const cfg = config(d, m);
    const leftCheck = validateInputs(inputs, cfg);
    if (!leftCheck.ok) return { ok: false, error: leftCheck.error };
    const left = leftCheck.inputs;
    let right = [];
    if (m !== 'ai') {
      const rightCheck = validateInputs(rightInputs || [], cfg);
      if (!rightCheck.ok) return { ok: false, error: rightCheck.error };
      right = rightCheck.inputs;
    }

    const rng = createRng((seed | 0));
    const s = initState(rng, cfg);
    let li = 0, ri = 0, ticks = 0;
    while (!s.done && ticks < cfg.max_ticks) {
      while (li < left.length && left[li].tick === ticks) {
        s.left_target = clampPaddle(left[li].y);
        li++;
      }
      if (m !== 'ai') {
        while (ri < right.length && right[ri].tick === ticks) {
          s.right_target = clampPaddle(right[ri].y);
          ri++;
        }
      }
      step(s, rng, cfg, m);
      ticks++;
    }
    if (!s.done) return { ok: false, error: 'Rundenlimit erreicht – Partie nicht beendet.' };
    if (li < left.length || ri < right.length) return { ok: false, error: 'Eingaben nach Matchende.' };

    const won = s.winner === 'left';
    let flags = 0;
    if (s.max_rally >= RALLY_FLAG) flags |= 1;
    if (d === 'boss' && won && s.score_right === 0) flags |= 2;

    return {
      ok: true,
      error: '',
      seed: seed,
      difficulty: d,
      mode: m,
      ticks: ticks,
      duration: Math.ceil(ticks / TICK_RATE),
      score_left: s.score_left,
      score_right: s.score_right,
      winner: s.winner,
      won: won,
      max_rally: s.max_rally,
      rally_hits: s.rally_hits,
      hits: s.hits,
      total_points: s.total_points,
      serve_count: s.serve_count,
      flags: flags,
      final: {
        left_y: s.left_y,
        right_y: s.right_y,
        ball_x: s.ball_x,
        ball_y: s.ball_y,
        vx: s.vx,
        vy: s.vy,
        speed: s.speed,
        score_left: s.score_left,
        score_right: s.score_right,
        total_points: s.total_points,
        max_rally: s.max_rally,
        hits: s.hits,
        serve_count: s.serve_count,
        rng: rng.state(),
      },
    };
  }

  function autopilotInputs(seed, difficulty, strategy) {
    const d = difficulty && DIFFICULTIES[difficulty] ? difficulty : 'medium';
    const cfg = config(d);
    const rng = createRng((seed | 0));
    const s = initState(rng, cfg);
    const inputs = [];
    let lastTarget = Math.trunc(HEIGHT / 2);
    let ticks = 0;
    while (!s.done && ticks < cfg.max_ticks) {
      let target;
      if (strategy === 'lose') {
        target = PADDLE_MIN_Y;
      } else if (s.vx < 0) {
        const dist = (s.ball_x - BALL_R) - LEFT_FACE;
        const ticksToPaddle = dist > 0 ? Math.trunc(dist / -s.vx) : 0;
        target = predictY(s.ball_y, s.vy, ticksToPaddle, BALL_R, HEIGHT);
        target = clampPaddle(target);
      } else {
        target = Math.trunc(HEIGHT / 2);
      }
      if (target !== lastTarget) {
        inputs.push({ tick: ticks, y: target });
        lastTarget = target;
      }
      s.left_target = target;
      step(s, rng, cfg, 'ai');
      ticks++;
    }
    return inputs;
  }

  return {
    TICK_RATE: TICK_RATE,
    WIDTH: WIDTH,
    HEIGHT: HEIGHT,
    SCALE: SCALE,
    BALL_R: BALL_R,
    PADDLE_W: PADDLE_W,
    PADDLE_H: PADDLE_H,
    LEFT_X: LEFT_X,
    RIGHT_X: RIGHT_X,
    LEFT_FACE: LEFT_FACE,
    RIGHT_FACE: RIGHT_FACE,
    PADDLE_MIN_Y: PADDLE_MIN_Y,
    PADDLE_MAX_Y: PADDLE_MAX_Y,
    PLAYER_SPEED: PLAYER_SPEED,
    MAX_TICKS: MAX_TICKS,
    MAX_INPUTS: MAX_INPUTS,
    DIFFICULTIES: DIFFICULTIES,
    config: config,
    createRng: createRng,
    clampPaddle: clampPaddle,
    predictY: predictY,
    validateInputs: validateInputs,
    initState: initState,
    step: step,
    replay: replay,
    autopilotInputs: autopilotInputs,
  };
});
