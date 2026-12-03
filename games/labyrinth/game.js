/**
 * NEXUS Arcade – Labyrinth malen (Slide-Paint)
 * ============================================================
 * Eine Bewegung läuft immer bis zur nächsten Wand – anhalten ist
 * nicht möglich. Ziel ist es, jeden Boden des Labyrinths zu bemalen.
 * Bereits bemalte Felder dürfen erneut überquert werden.
 *
 * Für eingeloggte Spieler erzeugt der Server die komplette Runde. Der Client
 * sendet beim Abschluss nur die Zugfolge je Level; die Wertung prüft sie
 * gegen die gespeicherten Serverlevel. Gäste spielen dieselbe Mechanik mit
 * lokal erzeugten Leveln ohne Punkte.
 *
 * Vanilla JS · nutzt window.Platform für Session, Punkte & Spielstände.
 */
(function () {
  'use strict';

  const root = document.querySelector('.gp-maze');
  if (!root) return;

  const GAME_KEY = root.dataset.gameKey || 'maze';
  const P = window.Platform;
  const $ = (id) => document.getElementById(id);
  // Eine Runde umfasst 15 Level; das deckt auch die 15-Level-Achievements ab.
  const ROUND_LEVELS = 15;

  const DIFFS = {
    easy:   { n: 5, target: 13, min: 9,  label: 'Leicht' },
    medium: { n: 6, target: 20, min: 14, label: 'Mittel' },
    hard:   { n: 7, target: 28, min: 20, label: 'Schwer' },
  };

  // 0 = oben, 1 = unten, 2 = links, 3 = rechts
  const DIRS = [[-1, 0], [1, 0], [0, -1], [0, 1]];
  const DIR_NAMES = ['up', 'down', 'left', 'right'];

  // ------------------------------------------------------------------ Zustand

  const S = {
    difficulty: 'medium',
    n: 6,
    wall: null,
    painted: null,
    player: 0,
    start: 0,
    floorCount: 0,
    paintedCount: 0,
    par: 1,
    solved: 0,
    totalStars: 0,
    perfect: 0,
    moves: 0,
    levelMoves: 0,
    resets: 0,
    levelResets: 0,
    duration: 0,
    levelTime: 0,
    completed: false,
    started: false,
    finished: false,
    token: null,
    tokenPromise: null,
    timerId: null,
    saveTimerId: null,
    els: [],
    undoStack: [],
    swipeStart: null,
    seed: 0,
    levels: [],
    maxLevels: ROUND_LEVELS,
    routes: [],
    levelRoute: [],
  };

  // ------------------------------------------------------------------ Helfer

  function shuffle(arr) {
    const a = arr.slice();
    for (let i = a.length - 1; i > 0; i--) {
      const j = Math.floor(Math.random() * (i + 1));
      [a[i], a[j]] = [a[j], a[i]];
    }
    return a;
  }

  function inBounds(r, c, n) {
    return r >= 0 && c >= 0 && r < n && c < n;
  }

  // ------------------------------------------------------------------ Erzeugung

  /**
   * Baut ein Labyrinth aus einer Lösungsroute:
   *  - Bewegung läuft bis zur Wand.
   *  - Kurz davor wird ggf. eine Wand gesetzt, damit der Zug dort endet.
   *  - Am Ende werden alle nicht bemalten Felder zu Wänden.
   *  - Die aufgezeichnete Route wird auf dem fertigen Brett nachgespielt
   *    und muss exakt alle Bodenfelder bemalen.
   */
  function buildMaze(conf) {
    const n = conf.n;
    const total = n * n;
    const wall = new Uint8Array(total);
    const painted = new Uint8Array(total);

    let pos = Math.floor(Math.random() * total);
    const start = pos;
    painted[pos] = 1;
    let count = 1;

    const dirs = [];
    let guard = total * 8;

    while (guard-- > 0 && count < conf.target + 8 && dirs.length < 120) {
      if (count >= conf.target && dirs.length >= 5 && Math.random() < 0.35) break;

      let moved = false;
      const order = shuffle([0, 1, 2, 3]);

      for (let oi = 0; oi < order.length && !moved; oi++) {
        const dir = order[oi];
        const d = DIRS[dir];
        const r0 = Math.floor(pos / n), c0 = pos % n;
        const run = [];
        let r = r0 + d[0], c = c0 + d[1];
        while (inBounds(r, c, n) && wall[r * n + c] === 0) {
          run.push(r * n + c);
          r += d[0];
          c += d[1];
        }
        if (!run.length) continue;

        const stops = [];
        let newCells = 0;

        for (let s = 0; s < run.length; s++) {
          if (!painted[run[s]]) newCells++;
          if (newCells === 0) continue;

          const beyondR = Math.floor(run[s] / n) + d[0];
          const beyondC = (run[s] % n) + d[1];
          let wallAt = -1;

          if (inBounds(beyondR, beyondC, n)) {
            const beyond = beyondR * n + beyondC;
            if (wall[beyond] === 0) {
              if (painted[beyond]) continue; // bemalte Felder dürfen keine Wand werden
              wallAt = beyond;
            }
          }

          stops.push({
            s: s,
            wallAt: wallAt,
            newCount: newCells,
            far: s === run.length - 1,
            weight: Math.max(1, newCells) * (s === run.length - 1 ? 1.5 : 1),
          });
        }

        if (!stops.length) continue;

        let totalWeight = 0;
        stops.forEach((st) => { totalWeight += st.weight; });
        let pick = Math.random() * totalWeight;
        let chosen = stops[0];
        for (let si = 0; si < stops.length; si++) {
          pick -= stops[si].weight;
          if (pick <= 0) { chosen = stops[si]; break; }
        }

        if (chosen.wallAt >= 0) wall[chosen.wallAt] = 1;

        for (let si = 0; si <= chosen.s; si++) {
          const idx = run[si];
          if (!painted[idx]) {
            painted[idx] = 1;
            count++;
          }
        }
        pos = run[chosen.s];
        dirs.push(dir);
        moved = true;
      }

      if (!moved) break;
    }

    if (dirs.length === 0 || count < conf.min) return null;

    // Alle nicht bemalten Felder werden Wände.
    for (let i = 0; i < total; i++) {
      if (!painted[i]) wall[i] = 1;
    }

    // Selbstprüfung: Route auf dem fertigen Brett nachspielen.
    const check = new Uint8Array(total);
    check[start] = 1;
    let p = start;
    for (let i = 0; i < dirs.length; i++) {
      const d = DIRS[dirs[i]];
      let r = Math.floor(p / n) + d[0];
      let c = (p % n) + d[1];
      while (inBounds(r, c, n) && wall[r * n + c] === 0) {
        check[r * n + c] = 1;
        p = r * n + c;
        r += d[0];
        c += d[1];
      }
    }

    let checkCount = 0;
    let mismatch = false;
    for (let i = 0; i < total; i++) {
      if (check[i]) checkCount++;
      if (!!check[i] !== !!painted[i]) { mismatch = true; break; }
    }
    if (mismatch || checkCount !== count) return null;

    return {
      n: n,
      wall: wall,
      painted: painted,
      start: start,
      player: start,
      floorCount: count,
      par: dirs.length,
    };
  }

  function fallbackMaze(conf) {
    const n = conf.n;
    const total = n * n;
    const wall = new Uint8Array(total).fill(1);
    const len = Math.min(conf.target, n);
    const row = Math.floor(Math.random() * n);
    const c0 = Math.floor(Math.random() * (n - len + 1));
    const start = row * n + c0;

    for (let i = 0; i < len; i++) wall[row * n + c0 + i] = 0;

    const painted = new Uint8Array(total);
    painted[start] = 1;
    return {
      n: n, wall: wall, painted: painted, start: start, player: start,
      floorCount: len, par: 1,
    };
  }

  function generateMaze(difficulty) {
    const conf = DIFFS[difficulty] || DIFFS.medium;
    let best = null;
    let bestDiff = Infinity;

    for (let attempt = 0; attempt < 90; attempt++) {
      const maze = buildMaze(conf);
      if (!maze) continue;
      const diff = Math.abs(maze.floorCount - conf.target);
      if (diff < bestDiff) {
        best = maze;
        bestDiff = diff;
      }
      if (maze.floorCount >= conf.min && diff <= 3) break;
    }

    return best || fallbackMaze(conf);
  }

  /** Client-Maze in das kompakte Serverformat bringen (für Gastrunden). */
  function mazeToLevel(maze) {
    let walls = '';
    for (let i = 0; i < maze.n * maze.n; i++) walls += maze.wall[i] ? '1' : '0';
    return {
      n: maze.n,
      walls: walls,
      start: maze.start,
      floor_count: maze.floorCount,
      par: maze.par,
    };
  }

  /** Prüft, ob ein gespeichertes Level die nötigen Felder hat. */
  function isLevelLike(level) {
    if (!level || typeof level !== 'object') return false;
    const n = parseInt(level.n, 10);
    const walls = typeof level.walls === 'string' ? level.walls : '';
    const start = parseInt(level.start, 10);
    return n >= 4 && n <= 12 && walls.length === n * n
      && Number.isInteger(start) && start >= 0 && start < n * n
      && walls[start] === '0';
  }

  /** Aktuelles Level aus einem alten Gast-Spielstand rekonstruieren. */
  function savedLevelFromState(state) {
    const n = parseInt(state.n, 10);
    const walls = typeof state.walls === 'string' ? state.walls : '';
    const start = parseInt(state.start, 10);
    if (!isLevelLike({ n: n, walls: walls, start: start })) return null;

    let floorCount = 0;
    for (let i = 0; i < n * n; i++) if (walls[i] === '0') floorCount++;
    return {
      n: n,
      walls: walls,
      start: start,
      floor_count: floorCount,
      par: Math.max(1, parseInt(state.par, 10) || 1),
    };
  }

  /** Serverlevel in den Spielzustand übernehmen. */
  function levelToMaze(level) {
    const n = parseInt(level.n, 10);
    const walls = typeof level.walls === 'string' ? level.walls : '';
    const wall = new Uint8Array(n * n);
    let floorCount = 0;
    for (let i = 0; i < n * n; i++) {
      wall[i] = walls[i] === '1' ? 1 : 0;
      if (!wall[i]) floorCount++;
    }
    const painted = new Uint8Array(n * n);
    const start = parseInt(level.start, 10);
    painted[start] = 1;
    return {
      n: n,
      wall: wall,
      painted: painted,
      start: start,
      player: start,
      floorCount: floorCount || parseInt(level.floor_count, 10) || 0,
      par: Math.max(1, parseInt(level.par, 10) || 1),
    };
  }

  function guestLevels() {
    const levels = [];
    for (let i = 0; i < ROUND_LEVELS; i++) levels.push(mazeToLevel(generateMaze(S.difficulty)));
    return levels;
  }

  // ------------------------------------------------------------------ Rendering

  function buildBoard() {
    const board = $('mz-board');
    board.style.setProperty('--maze-cols', String(S.n));
    board.innerHTML = '';
    S.els = [];
    const frag = document.createDocumentFragment();
    for (let i = 0; i < S.n * S.n; i++) {
      const el = document.createElement('div');
      el.className = 'maze-tile';
      el.dataset.idx = String(i);
      S.els.push(el);
      frag.appendChild(el);
    }
    board.appendChild(frag);
  }

  function paintBoard() {
    for (let i = 0; i < S.n * S.n; i++) {
      const el = S.els[i];
      if (!el) continue;
      let cls = 'maze-tile ' + (S.wall[i] ? 'is-wall' : 'is-floor');
      if (!S.wall[i] && S.painted[i]) cls += ' is-painted';
      if (i === S.player) cls += ' is-player';
      el.className = cls;
    }
  }

  function updateProgress() {
    const pct = S.floorCount > 0 ? Math.round((S.paintedCount / S.floorCount) * 100) : 0;
    $('mz-progress-fill').style.width = pct + '%';
    $('mz-progress-label').textContent = S.paintedCount + ' / ' + S.floorCount + ' Felder';
    $('mz-progress').setAttribute('aria-valuenow', String(pct));
  }

  function syncDiffButtons() {
    const group = $('mz-diff-group');
    if (!group) return;
    group.querySelectorAll('.diff-btn').forEach((btn) => {
      const active = btn.dataset.diff === S.difficulty;
      btn.classList.toggle('active', active);
      btn.setAttribute('aria-pressed', active ? 'true' : 'false');
    });
  }

  function updateHud() {
    const level = S.completed ? S.solved : S.solved + 1;
    $('mz-level').textContent = String(level);
    $('mz-stars').textContent = String(S.totalStars);
    $('mz-moves').textContent = String(S.moves);
    $('mz-time').textContent = P.formatTime(S.duration);
    $('mz-undo').disabled = S.finished || S.completed || S.undoStack.length === 0;
    $('mz-restart').disabled = S.finished || S.completed;
    $('mz-finish').disabled = S.finished || S.solved === 0;
    syncDiffButtons();
    $('mz-diff-label').textContent = (DIFFS[S.difficulty] || DIFFS.medium).label;
  }

  function refresh() {
    paintBoard();
    updateProgress();
    updateHud();
  }

  // ------------------------------------------------------------------ Bewegung

  function pushUndo() {
    S.undoStack.push({
      player: S.player,
      painted: S.painted.slice(),
      paintedCount: S.paintedCount,
      moves: S.moves,
      levelMoves: S.levelMoves,
      route: S.levelRoute.slice(),
    });
    if (S.undoStack.length > 80) S.undoStack.shift();
  }

  function canMove(dir) {
    const d = DIRS[dir];
    if (!d) return false;
    const r = Math.floor(S.player / S.n) + d[0];
    const c = (S.player % S.n) + d[1];
    return inBounds(r, c, S.n) && S.wall[r * S.n + c] === 0;
  }

  /**
   * Einzelfeld-Schritt auf ein bereits bemaltes Nachbarfeld.
   *
   * Rutschen läuft immer bis zur Wand – dadurch konnte man in Sackgassen
   * hängen bleiben, obwohl noch unbemalte Böden erreichbar wären. Mit dem
   * Schritt auf ein bemaltes Nachbarfeld kann man jederzeit zurücklaufen und
   * die restlichen Böden ansteuern: Jede Stellung bleibt damit auflösbar.
   */
  function stepTo(idx) {
    if (!S.started || S.finished || S.completed) return false;
    if (!$('mz-overlay').hidden) return false;

    const size = S.n;
    const pr = Math.floor(S.player / size), pc = S.player % size;
    const r = Math.floor(idx / size), c = idx % size;
    if (Math.abs(r - pr) + Math.abs(c - pc) !== 1) return false;
    if (S.wall[idx] || !S.painted[idx]) return false;

    pushUndo();
    const dr = r - pr, dc = c - pc;
    const dir = DIRS.findIndex(([er, ec]) => er === dr && ec === dc);
    if (dir < 0) return false;
    S.player = idx;
    S.levelRoute.push(4 + dir);
    refresh();
    saveSoon();
    return true;
  }

  function slide(dir) {
    if (!S.started || S.finished || S.completed) return;
    if (!$('mz-overlay').hidden) return;

    const d = DIRS[dir];
    if (!d) return;
    if (!canMove(dir)) {
      const board = $('mz-board');
      board.classList.remove('is-shake');
      void board.offsetWidth;
      board.classList.add('is-shake');
      return;
    }

    pushUndo();

    let r = Math.floor(S.player / S.n) + d[0];
    let c = (S.player % S.n) + d[1];
    let newly = 0;
    let last = S.player;

    while (inBounds(r, c, S.n) && S.wall[r * S.n + c] === 0) {
      const idx = r * S.n + c;
      if (!S.painted[idx]) {
        S.painted[idx] = 1;
        newly++;
      }
      last = idx;
      r += d[0];
      c += d[1];
    }

    if (last === S.player) return;

    S.player = last;
    S.paintedCount += newly;
    S.moves++;
    S.levelMoves++;
    S.levelRoute.push(dir);

    refresh();
    saveSoon();

    if (S.paintedCount >= S.floorCount) completeLevel();
  }

  function undo() {
    if (S.finished || S.completed || !S.undoStack.length) return;
    const st = S.undoStack.pop();
    S.player = st.player;
    S.painted = st.painted;
    S.paintedCount = st.paintedCount;
    S.moves = st.moves;
    S.levelMoves = st.levelMoves;
    S.levelRoute = Array.isArray(st.route) ? st.route.slice() : [];
    S.completed = false;
    refresh();
    saveSoon();
  }

  function resetLevel() {
    if (S.finished || S.completed) return;
    pushUndo();
    S.resets++;
    S.levelResets++;
    S.painted = new Uint8Array(S.n * S.n);
    S.painted[S.start] = 1;
    S.paintedCount = 1;
    S.player = S.start;
    S.levelMoves = 0;
    S.levelRoute = [];
    S.completed = false;
    refresh();
    saveSoon();
    P.toast('Level zurückgesetzt – du startest wieder am Anfangsfeld.', 'info');
  }

  // ------------------------------------------------------------------ Level

  function loadMaze(maze, route) {
    S.n = maze.n;
    S.wall = maze.wall;
    S.start = maze.start;
    S.player = maze.player;
    S.painted = new Uint8Array(S.n * S.n);
    S.floorCount = maze.floorCount;

    // Beim Fortsetzen wird der gespeicherte Bemalungsstand mitgegeben. Ohne
    // diese Übernahme würde zwar die Zählung stimmen, das Brett aber nur das
    // Startfeld zeigen – der alte Fortschritt wäre sichtbar verloren.
    if (maze.painted && maze.painted.length === S.n * S.n) {
      S.painted.set(maze.painted);
    } else {
      S.painted[S.start] = 1;
    }
    S.painted[S.start] = 1;
    S.paintedCount = 0;
    for (let i = 0; i < S.n * S.n; i++) {
      if (!S.wall[i] && S.painted[i]) S.paintedCount++;
    }
    if (S.paintedCount === 0) {
      S.painted[S.start] = 1;
      S.paintedCount = 1;
    }
    S.par = Math.max(1, maze.par);
    S.completed = false;
    S.levelTime = 0;
    S.levelMoves = 0;
    S.levelResets = 0;
    S.undoStack = [];
    S.levelRoute = Array.isArray(route) ? route.slice() : [];

    buildBoard();
    refresh();
    $('mz-overlay').hidden = true;
  }

  function nextLevel() {
    const level = S.levels[S.solved];
    if (!level) {
      finishRound('complete');
      return;
    }
    loadMaze(levelToMaze(level));
    startTimer();
    saveSoon();
  }

  function starsForLevel() {
    const three = Math.ceil(S.par * 1.1) + 2;
    const two = Math.ceil(S.par * 1.5) + 5;
    let stars = 1;
    if (S.levelMoves <= three) stars = 3;
    else if (S.levelMoves <= two) stars = 2;
    if (S.levelResets > 0) stars = Math.max(1, stars - 1);
    if (S.levelResets >= 2) stars = 1;
    return stars;
  }

  function repeatStars(n) {
    return '⭐'.repeat(n) + '☆'.repeat(3 - n);
  }

  function completeLevel() {
    if (S.completed) return;
    S.completed = true;
    const completedLevel = S.solved + 1;
    const stars = starsForLevel();

    S.totalStars += stars;
    if (stars === 3) S.perfect++;
    S.routes.push(S.levelRoute.slice());
    S.levelRoute = [];
    S.solved++;

    stopTimer();
    refresh();
    saveCompleted();

    // Nach dem letzten Level direkt die Runde werten.
    if (S.solved >= S.maxLevels) {
      finishRound('complete');
      return;
    }

    showOverlay({
      icon: '🎨',
      title: 'Level ' + completedLevel + ' bemalt!',
      sub: 'Jeder Boden ist bemalt – weiter zum nächsten Labyrinth.',
      stars: repeatStars(stars),
      facts: [
        ['Züge', String(S.levelMoves)],
        ['Par', String(S.par)],
        ['Zeit', P.formatTime(S.levelTime)],
      ],
      actions: [
        {
          label: 'Weiter ▶ Level ' + (completedLevel + 1),
          cls: 'btn btn-primary',
          onClick: () => {
            $('mz-overlay').hidden = true;
            nextLevel();
          },
        },
        {
          label: '🏁 Runde beenden',
          cls: 'btn btn-ghost',
          onClick: () => finishRound('manual'),
        },
      ],
    });
  }

  // ------------------------------------------------------------------ Overlay

  function showOverlay(opts) {
    $('mz-ov-icon').textContent = opts.icon || '🎉';
    $('mz-ov-title').textContent = opts.title || '';
    $('mz-ov-sub').textContent = opts.sub || '';
    $('mz-ov-stars').textContent = opts.stars || '';
    $('mz-ov-stars').hidden = !opts.stars;

    const facts = $('mz-ov-facts');
    facts.innerHTML = '';
    (opts.facts || []).forEach(([label, value]) => {
      const wrap = document.createElement('div');
      const strong = document.createElement('strong');
      strong.textContent = value;
      wrap.appendChild(strong);
      wrap.appendChild(document.createTextNode(label));
      facts.appendChild(wrap);
    });
    facts.hidden = !(opts.facts && opts.facts.length);

    $('mz-ov-reward').hidden = true;

    const actions = $('mz-ov-actions');
    actions.innerHTML = '';
    (opts.actions || []).forEach((a) => {
      let el;
      if (a.href) {
        el = document.createElement('a');
        el.href = a.href;
      } else {
        el = document.createElement('button');
        el.type = 'button';
        el.addEventListener('click', a.onClick);
      }
      el.className = a.cls || 'btn btn-primary';
      el.textContent = a.label;
      actions.appendChild(el);
    });

    $('mz-overlay').hidden = false;
  }

  // ------------------------------------------------------------------ Abschluss

  async function finishRound(reason) {
    if (S.finished || S.solved === 0) return;
    S.finished = true;
    S.completed = false;
    stopTimer();
    P.clearSave(GAME_KEY).catch(() => {});
    refresh();

    let awarded = null;
    let token = S.token;
    if (!token && S.tokenPromise) {
      try { token = await S.tokenPromise; } catch (err) { token = null; }
    }
    S.tokenPromise = null;
    if (token) {
      awarded = await P.submitResult(token, {
        // Nur die Zugfolge ist für die Serverprüfung relevant. Die Aggregate
        // bleiben für ältere Clients/Anzeigen enthalten, werden aber nicht
        // mehr für die Wertung verwendet.
        routes: S.routes,
        levels: S.solved,
        moves: S.moves,
        stars: S.totalStars,
        perfect_levels: S.perfect,
        duration_seconds: S.duration,
      });
      S.token = null;
    }

    let reward = '';
    if (awarded && awarded.points > 0) {
      reward = '💠 <strong>+' + awarded.points + ' Punkte</strong> · +' + awarded.xp + ' XP';
      if (awarded.personal_best) reward += '<br>🚀 Neuer persönlicher Rekord!';
      if (awarded.level_up) reward += '<br>⭐ Level-Up! Level ' + awarded.level + '!';
      (awarded.achievements || []).forEach((a) => {
        reward += '<br>' + a.icon + ' <strong>' + a.name + '</strong>';
      });
    }

    showOverlay({
      icon: S.solved > 0 ? '🏁' : '🎨',
      title: 'Runde beendet',
      sub: S.solved + ' Labyrinthe bemalt · ' + S.totalStars + ' Sterne',
      stars: '',
      facts: [
        ['Level', String(S.solved)],
        ['Sterne', String(S.totalStars)],
        ['Züge', String(S.moves)],
        ['Zeit', P.formatTime(S.duration)],
      ],
      actions: [
        {
          label: '🔄 Neue Runde',
          cls: 'btn btn-primary',
          onClick: () => startRun(S.difficulty),
        },
        {
          label: '📚 Zur Spieleübersicht',
          cls: 'btn btn-ghost',
          href: P.url('games.php'),
        },
      ],
    });

    if (reward) {
      const box = $('mz-ov-reward');
      box.innerHTML = reward;
      box.hidden = false;
    }
  }

  // ------------------------------------------------------------------ Timer & Speichern

  function startTimer() {
    stopTimer();
    if (!S.started || S.finished) return;
    S.timerId = setInterval(() => {
      if (!S.started || S.finished) return;
      if (document.hidden || !$('mz-overlay').hidden) return;
      S.duration++;
      S.levelTime++;
      updateHud();
      if (S.duration % 15 === 0) saveNow();
    }, 1000);
  }

  function stopTimer() {
    if (S.timerId) {
      clearInterval(S.timerId);
      S.timerId = null;
    }
  }

  function saveSoon() {
    if (S.saveTimerId) clearTimeout(S.saveTimerId);
    S.saveTimerId = setTimeout(saveNow, 600);
  }

  function baseState() {
    let painted = '';
    for (let i = 0; i < S.n * S.n; i++) painted += S.painted[i] ? '1' : '0';
    let walls = '';
    for (let i = 0; i < S.n * S.n; i++) walls += S.wall[i] ? '1' : '0';

    const state = {
      v: 3,
      started: true,
      finished: false,
      difficulty: S.difficulty,
      solved: S.solved,
      totalStars: S.totalStars,
      perfect: S.perfect,
      moves: S.moves,
      levelMoves: S.levelMoves,
      levelResets: S.levelResets,
      resets: S.resets,
      duration: S.duration,
      levelTime: S.levelTime,
      n: S.n,
      start: S.start,
      player: S.player,
      par: S.par,
      walls: walls,
      painted: painted,
      completed: S.completed,
      seed: S.seed,
      token: S.token,
      routes: S.routes,
      levelRoute: S.levelRoute,
    };
    // Gäste haben keinen Server-Seed. Ohne die Level wäre ein Fortsetzen nur
    // mit neu erzeugten Labyrinthen möglich und würde den alten Stand
    // verwerfen. Eingeloggte Nutzer holen die Level weiterhin vom Server.
    if (P.isGuest) state.levels = S.levels;
    return state;
  }

  function saveNow() {
    if (!S.started || S.finished || !S.wall) return;
    if (!$('mz-overlay').hidden && !S.completed) return;
    P.saveGame(GAME_KEY, baseState()).catch(() => {});
  }

  function saveCompleted() {
    if (!S.started) return;
    P.saveGame(GAME_KEY, baseState()).catch(() => {});
  }

  // ------------------------------------------------------------------ Start

  /**
   * Serverrunde starten und die Level abholen. Gäste und fehlgeschlagene
   * Starts fallen auf lokal erzeugte Level zurück (ohne Wertung).
   */
  async function beginSession(seed, guestLevelsOverride) {
    S.token = null;
    S.tokenPromise = null;
    S.levels = [];
    S.seed = 0;
    if (P.isGuest) {
      // Beim Fortsetzen sind die Level bereits im Spielstand; dann nicht
      // noch einmal 15 Labyrinthe erzeugen.
      S.levels = Array.isArray(guestLevelsOverride) && guestLevelsOverride.length
        ? guestLevelsOverride
        : guestLevels();
      return;
    }

    const payload = { game_key: GAME_KEY, difficulty: S.difficulty };
    if (seed) payload.seed = seed;
    let res = null;
    try { res = await P.post('/start-game.php', payload); } catch (err) { res = null; }

    if (res && res.ok && res.token && res.maze && Array.isArray(res.maze.levels)) {
      S.token = res.token;
      S.tokenPromise = Promise.resolve(res.token);
      S.seed = parseInt(res.maze.seed, 10) || 0;
      S.levels = res.maze.levels;
      return;
    }

    if (res && res.error) P.toast(res.error, 'error');
    // Ohne Serverlevel kann die Runde nicht gewertet werden. Lokal spielbar
    // bleiben, damit ein Netzwerkfehler den Spaß nicht blockiert.
    S.levels = guestLevels();
  }

  async function startRun(difficulty) {
    if (S.saveTimerId) { clearTimeout(S.saveTimerId); S.saveTimerId = null; }
    stopTimer();
    P.clearSave(GAME_KEY).catch(() => {});

    S.difficulty = DIFFS[difficulty] ? difficulty : 'medium';
    // Während die Serverlevel geladen werden, keine Eingaben auf dem alten
    // Brett annehmen. Danach wird die Runde freigeschaltet.
    S.started = false;
    S.finished = false;
    S.solved = 0;
    S.totalStars = 0;
    S.perfect = 0;
    S.moves = 0;
    S.resets = 0;
    S.duration = 0;
    S.routes = [];
    S.levelRoute = [];
    S.maxLevels = ROUND_LEVELS;

    await beginSession();
    S.maxLevels = Math.max(1, Math.min(ROUND_LEVELS, S.levels.length || ROUND_LEVELS));
    const level = S.levels[0];
    loadMaze(level ? levelToMaze(level) : generateMaze(S.difficulty));
    S.started = true;
    startTimer();
    saveSoon();
  }

  async function resumeRun(state) {
    S.difficulty = DIFFS[state.difficulty] ? state.difficulty : 'medium';
    S.started = false;
    S.finished = false;
    S.solved = Math.max(0, Math.min(ROUND_LEVELS, parseInt(state.solved, 10) || 0));
    S.totalStars = Math.max(0, parseInt(state.totalStars, 10) || 0);
    S.perfect = Math.max(0, Math.min(S.solved, parseInt(state.perfect, 10) || 0));
    S.moves = Math.max(0, parseInt(state.moves, 10) || 0);
    S.resets = Math.max(0, parseInt(state.resets, 10) || 0);
    S.duration = Math.max(0, parseInt(state.duration, 10) || 0);
    S.routes = Array.isArray(state.routes) ? state.routes : [];
    S.levelRoute = Array.isArray(state.levelRoute) ? state.levelRoute : [];
    S.maxLevels = ROUND_LEVELS;
    const savedLevels = (Array.isArray(state.levels) ? state.levels : []).filter(isLevelLike);
    const savedCurrentLevel = savedLevelFromState(state);
    const savedToken = typeof state.token === 'string' && /^[a-f0-9]{64}$/.test(state.token)
      ? state.token : null;

    await beginSession(
      parseInt(state.seed, 10) || 0,
      P.isGuest && savedLevels.length === ROUND_LEVELS ? savedLevels : null
    );
    // Die alte Session weiterverwenden: Sonst würde die Serverdauer beim
    // Fortsetzen neu starten und eine echte, lange Runde als "zu schnell"
    // abgelehnt. Der Server prüft das Token ohnehin gegen Nutzer und Spiel.
    if (savedToken) {
      S.token = savedToken;
      S.tokenPromise = Promise.resolve(savedToken);
    }

    // Im Gastmodus gibt es keinen Server-Seed, aus dem die Level erneut
    // erzeugt werden könnten. Gespeicherte Level übernehmen; bei alten
    // Spielständen ohne Level-Liste wenigstens das aktuelle Level erhalten
    // und nur die noch nicht gespielten Level neu erzeugen.
    if (P.isGuest) {
      if (savedLevels.length === ROUND_LEVELS) {
        S.levels = savedLevels;
      } else {
        S.levels = [];
        for (let i = 0; i < ROUND_LEVELS; i++) {
          if (i === S.solved && savedCurrentLevel && !state.completed) {
            S.levels.push(savedCurrentLevel);
          } else {
            S.levels.push(mazeToLevel(generateMaze(S.difficulty)));
          }
        }
      }
    }

    S.maxLevels = Math.max(1, Math.min(ROUND_LEVELS, S.levels.length || ROUND_LEVELS));
    if (S.solved >= S.maxLevels) {
      finishRound('complete');
      return;
    }

    const expected = S.levels[S.solved] || null;
    const n = parseInt(state.n, 10);
    const walls = typeof state.walls === 'string' ? state.walls : '';
    const painted = typeof state.painted === 'string' ? state.painted : '';
    const start = parseInt(state.start, 10);
    const player = parseInt(state.player, 10);

    const valid = !!expected
      && String(expected.walls) === walls
      && parseInt(expected.start, 10) === start
      && n >= 4 && n <= 12 && walls.length === n * n && painted.length === n * n
      && Number.isInteger(start) && start >= 0 && start < n * n
      && Number.isInteger(player) && player >= 0 && player < n * n
      && walls[start] === '0' && walls[player] === '0';

    if (!valid) {
      if (expected) {
        loadMaze(levelToMaze(expected));
        S.levelRoute = [];
      } else {
        loadMaze(generateMaze(S.difficulty));
      }
    } else {
      const wall = new Uint8Array(n * n);
      const paint = new Uint8Array(n * n);
      let floorCount = 0;
      for (let i = 0; i < n * n; i++) {
        wall[i] = walls[i] === '1' ? 1 : 0;
        if (!wall[i]) floorCount++;
        if (painted[i] === '1' && !wall[i]) paint[i] = 1;
      }
      if (!paint[start]) paint[start] = 1;
      if (!paint[player]) paint[player] = 1;

      loadMaze({
        n: n, wall: wall, painted: paint, start: start, player: player,
        floorCount: floorCount, par: Math.max(1, parseInt(state.par, 10) || 1),
      }, S.levelRoute);
      // loadMaze zählt die bemalten Felder bereits selbst.
      S.levelMoves = Math.max(0, parseInt(state.levelMoves, 10) || 0);
      S.levelResets = Math.max(0, parseInt(state.levelResets, 10) || 0);
      S.levelTime = Math.max(0, parseInt(state.levelTime, 10) || 0);
      S.completed = !!state.completed;

      if (S.completed || S.paintedCount >= S.floorCount) {
        // Bereits fertig gespeichert → direkt mit dem nächsten Level weitermachen.
        const next = S.levels[S.solved];
        if (next) loadMaze(levelToMaze(next));
        else finishRound('complete');
      } else {
        refresh();
      }
    }

    S.started = true;
    startTimer();
    saveSoon();
  }

  // ------------------------------------------------------------------ Events

  const KEYMAP = {
    ArrowUp: 0, ArrowDown: 1, ArrowLeft: 2, ArrowRight: 3,
    w: 0, W: 0, s: 1, S: 1, a: 2, A: 2, d: 3, D: 3,
  };

  document.addEventListener('keydown', (e) => {
    if (e.ctrlKey || e.metaKey || e.altKey) return;
    if (!$('mz-overlay').hidden) return;
    const dir = KEYMAP[e.key];
    if (dir === undefined) return;
    const tag = (e.target.tagName || '').toLowerCase();
    if (tag === 'input' || tag === 'textarea' || tag === 'select') return;
    e.preventDefault();

    // Shift + Pfeil = einen Schritt auf ein bemaltes Nachbarfeld gehen.
    if (e.shiftKey) {
      const d = DIRS[dir];
      const r = Math.floor(S.player / S.n) + d[0];
      const c = (S.player % S.n) + d[1];
      if (inBounds(r, c, S.n)) stepTo(r * S.n + c);
      return;
    }
    slide(dir);
  });

  $('mz-dpad').addEventListener('click', (e) => {
    const btn = e.target.closest('button[data-dir]');
    if (!btn) return;
    slide(parseInt(btn.dataset.dir, 10));
  });

  $('mz-board').addEventListener('click', (e) => {
    const tile = e.target.closest('.maze-tile');
    if (!tile || !S.wall) return;
    const idx = parseInt(tile.dataset.idx, 10);
    if (!Number.isFinite(idx)) return;

    // Bemaltes Nachbarfeld angetippt → einen Schritt gehen (Rückweg aus
    // Sackgassen). Alles andere bleibt die gewohnte Rutsch-Bewegung.
    if (stepTo(idx)) return;

    const size = S.n;
    const pr = Math.floor(S.player / size), pc = S.player % size;
    const r = Math.floor(idx / size), c = idx % size;
    let dir = -1;
    if (r === pr && c < pc) dir = 2;
    else if (r === pr && c > pc) dir = 3;
    else if (c === pc && r < pr) dir = 0;
    else if (c === pc && r > pr) dir = 1;
    if (dir >= 0) slide(dir);
  });

  // Touch-Swipe
  const boardEl = $('mz-board');

  boardEl.addEventListener('touchstart', (e) => {
    if (e.touches.length === 1) {
      S.swipeStart = { x: e.touches[0].clientX, y: e.touches[0].clientY };
    }
  }, { passive: true });

  boardEl.addEventListener('touchmove', (e) => {
    if (S.swipeStart) e.preventDefault();
  }, { passive: false });

  boardEl.addEventListener('touchend', (e) => {
    if (!S.swipeStart) return;
    const t = e.changedTouches[0];
    const dx = t.clientX - S.swipeStart.x;
    const dy = t.clientY - S.swipeStart.y;
    S.swipeStart = null;
    if (Math.max(Math.abs(dx), Math.abs(dy)) < 24) return;
    if (Math.abs(dx) > Math.abs(dy)) slide(dx > 0 ? 3 : 2);
    else slide(dy > 0 ? 1 : 0);
  });

  $('mz-undo').addEventListener('click', undo);
  $('mz-restart').addEventListener('click', resetLevel);

  $('mz-finish').addEventListener('click', () => {
    if (S.solved === 0) {
      P.toast('Male zuerst ein Labyrinth fertig, um die Runde zu beenden.', 'info');
      return;
    }
    finishRound('manual');
  });

  $('mz-diff-group').addEventListener('click', async (e) => {
    const btn = e.target.closest('.diff-btn');
    if (!btn) return;
    const next = btn.dataset.diff;
    if (!DIFFS[next] || next === S.difficulty) return;
    if (S.solved > 0) {
      const ok = await P.confirm(
        'Schwierigkeit wechseln? Die laufende Runde startet neu (das aktuelle Ergebnis wird nicht eingereicht).',
        { title: 'Schwierigkeit wechseln', okLabel: 'Neu starten', cancelLabel: 'Weiter malen' }
      );
      if (!ok) {
        syncDiffButtons();
        return;
      }
    }
    startRun(next);
  });

  document.addEventListener('visibilitychange', () => {
    if (document.hidden) saveNow();
  });

  // ------------------------------------------------------------------ Init

  (async function init() {
    let resumed = false;
    try {
      const state = await P.loadGame(GAME_KEY);
      // v3 speichert die Server-/Gastlevel mit. Ältere Gast-Spielstände (v2)
      // bleiben fortsetzbar; das aktuelle Level wird aus den Brettdaten
      // rekonstruiert.
      const canResume = state && (state.v === 3 || (P.isGuest && state.v === 2));
      if (canResume && state.started && !state.finished
          && (parseInt(state.solved, 10) || 0) < ROUND_LEVELS) {
        const lvl = (parseInt(state.solved, 10) || 0) + 1;
        const go = await P.confirm(
          'Dein gespeichertes Labyrinth (Level ' + lvl + ') wurde gefunden – fortsetzen?',
          { title: 'Spielstand gefunden', okLabel: 'Fortsetzen ▶', cancelLabel: 'Neu beginnen' }
        );
        if (go) {
          resumeRun(state);
          resumed = true;
        } else {
          P.clearSave(GAME_KEY).catch(() => {});
        }
      }
    } catch (err) { /* ohne Spielstand neu starten */ }

    if (!resumed) startRun('medium');
  })();
})();
