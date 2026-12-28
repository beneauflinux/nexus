/**
 * NEXUS Arcade – Block Blast
 * ============================================================
 * Drei Blöcke pro Runde auf ein 8×8-Feld legen. Volle Reihen und
 * Spalten werden geräumt; aufeinanderfolgende Räumungen ergeben
 * Combos. Kein Block passt mehr → Runde vorbei.
 *
 * Vanilla JS · Nutzt window.Platform für Session, Punkte & Spielstände.
 */
(function () {
  'use strict';

  const root = document.querySelector('.gp-blast');
  if (!root) return;

  const GAME_KEY = root.dataset.gameKey || 'blockblast';
  const P = window.Platform;
  const $ = (id) => document.getElementById(id);
  const Result = window.GameResult;
  const N = 8;
  const COLORS = 8;
  const BEST_KEY = 'nxs_blockblast_best';
  const COMBO_STEP = 0.25;
  const COMBO_MAX = 5;
  const DRAG_STEP = 27;  // 24px Kachel + 3px Abstand im schwebenden Block
  const DRAG_LIFT = 76;  // Abstand des Blocks über dem Finger

  // Effekt-Slot: Staub beim Linienräumen. Die DOM-Ebene und alle Teilchen
  // liegen außerhalb von S; keine Spielregel und kein gespeicherter Zustand
  // hängt davon ab.
  const FX_IDS = ['dust', 'ember', 'gold'];

  function effectActive() {
    return window.GameEffects ? window.GameEffects.effectId(root, FX_IDS, GAME_KEY) : '';
  }

  function clearBlastFx() {
    const layer = $('blast-fx');
    if (window.GameEffects) {
      if (layer) window.GameEffects.clearLayer(layer);
      window.GameEffects.markApplied(root, '');
    }
  }

  /** Staub an den geräumten Zellen (nur bei aktivem Effekt und ohne reduzierte Bewegung). */
  function blastDust(indices) {
    if (!window.GameEffects) return;
    const effect = effectActive();
    if (!effect || !Array.isArray(indices) || !indices.length) {
      window.GameEffects.markApplied(root, '');
      return;
    }
    const layer = $('blast-fx');
    const board = $('blast-board');
    if (!layer || !board) return;
    const layerRect = layer.getBoundingClientRect();
    const points = [];
    const seen = {};
    for (let i = 0; i < indices.length && points.length < 24; i++) {
      const idx = parseInt(indices[i], 10);
      if (!Number.isFinite(idx) || idx < 0 || idx >= N * N || seen[idx]) continue;
      seen[idx] = true;
      const cell = S.cells[idx];
      if (!cell || typeof cell.getBoundingClientRect !== 'function') continue;
      const r = cell.getBoundingClientRect();
      if (r.width < 1 || r.height < 1) continue;
      points.push({
        x: r.left - layerRect.left + r.width / 2,
        y: r.top - layerRect.top + r.height / 2,
      });
    }
    if (!points.length) return;
    const created = window.GameEffects.burst(layer, points, {
      perPoint: 1,
      max: 24,
      lifeMs: effect === 'ember' ? 380 : 450,
      kind: effect,
      gameKey: GAME_KEY,
      allowed: true,
    });
    if (created > 0) window.GameEffects.markApplied(root, effect);
  }

  // Nur auf dem Testserver: Staub-Auslöser für den Browser-Test.
  if (root.getAttribute('data-e2e') === '1') {
    window.__blastE2E = {
      dust: function (indices) {
        blastDust(indices);
        return root.getAttribute('data-effect-applied') || '';
      },
      clear: function () { clearBlastFx(); },
    };
  }

  // ------------------------------------------------------------------ Formen

  // Alle Koordinaten sind bereits auf (0,0) normalisiert.
  const SHAPES = [
    { c: [[0, 0]], w: 2 },
    { c: [[0, 0], [0, 1]], w: 6 },
    { c: [[0, 0], [1, 0]], w: 6 },
    { c: [[0, 0], [0, 1], [0, 2]], w: 6 },
    { c: [[0, 0], [1, 0], [2, 0]], w: 6 },
    { c: [[0, 0], [0, 1], [0, 2], [0, 3]], w: 4 },
    { c: [[0, 0], [1, 0], [2, 0], [3, 0]], w: 4 },
    { c: [[0, 0], [0, 1], [0, 2], [0, 3], [0, 4]], w: 2 },
    { c: [[0, 0], [0, 1], [1, 0], [1, 1]], w: 6 },
    // Das kleine L (Pferdesprung) bekommt Gewicht 5, damit es nach den neuen
    // Formen mindestens so oft wie vorher (12/70) kommt.
    { c: [[0, 0], [0, 1], [1, 0]], w: 5 },
    { c: [[0, 0], [0, 1], [1, 1]], w: 5 },
    { c: [[0, 1], [1, 0], [1, 1]], w: 5 },
    { c: [[0, 0], [1, 0], [1, 1]], w: 5 },
    { c: [[0, 0], [0, 1], [1, 1], [1, 2]], w: 3 },
    { c: [[0, 1], [0, 2], [1, 0], [1, 1]], w: 3 },
    { c: [[0, 0], [0, 1], [0, 2], [1, 1]], w: 3 },
    { c: [[0, 0], [1, 0], [2, 0], [2, 1], [2, 2]], w: 2 },
    { c: [[0, 0], [0, 1], [0, 2], [1, 0], [1, 1]], w: 2 },
    { c: [[0, 0], [0, 1], [0, 2], [1, 0], [1, 1], [1, 2]], w: 1 },
    { c: [[0, 0], [0, 1], [0, 2], [1, 0], [1, 1], [1, 2], [2, 0], [2, 1], [2, 2]], w: 1 },
    { c: [[0, 0], [0, 1], [1, 0], [1, 1], [2, 0], [2, 1]], w: 1 },
    // Das L (vier Steine, drei in einer Reihe) und das gespiegelte J in allen
    // vier Drehungen. Das kleine Drei-Steine-L (Pferdesprung) steht oben.
    { c: [[0, 0], [1, 0], [2, 0], [2, 1]], w: 3 },
    { c: [[0, 0], [0, 1], [0, 2], [1, 0]], w: 3 },
    { c: [[0, 0], [0, 1], [1, 1], [2, 1]], w: 3 },
    { c: [[0, 2], [1, 0], [1, 1], [1, 2]], w: 3 },
    { c: [[0, 1], [1, 1], [2, 0], [2, 1]], w: 3 },
    { c: [[0, 0], [1, 0], [1, 1], [1, 2]], w: 3 },
    { c: [[0, 0], [0, 1], [1, 0], [2, 0]], w: 3 },
    { c: [[0, 0], [0, 1], [0, 2], [1, 2]], w: 3 },
    // Die große Ecke (V) in den übrigen drei Drehungen.
    { c: [[0, 0], [0, 1], [0, 2], [1, 0], [2, 0]], w: 2 },
    { c: [[0, 0], [0, 1], [0, 2], [1, 2], [2, 2]], w: 2 },
    { c: [[0, 2], [1, 2], [2, 0], [2, 1], [2, 2]], w: 2 },
  ];
  const SHAPE_WEIGHT = SHAPES.reduce((sum, s) => sum + s.w, 0);

  // ------------------------------------------------------------------ Zustand

  const S = {
    board: new Array(N * N).fill(null),
    pieces: [],
    cells: [],
    selected: -1,
    score: 0,
    best: 0,
    serverBest: 0,
    lines: 0,
    streak: 0,
    maxClear: 0,
    piecesPlaced: 0,
    duration: 0,
    started: false,
    finished: false,
    busy: false,
    token: null,
    gen: 0,
    timerId: null,
    saveTimerId: null,
    drag: null,
    ghostCells: [],
  };

  // ------------------------------------------------------------------ Helfer

  function fmt(n) {
    return Number(n || 0).toLocaleString('de-DE');
  }

  function shapeOf(slot) {
    const p = S.pieces[slot];
    return p ? SHAPES[p.shape].c : null;
  }

  function canPlace(cells, r0, c0) {
    for (let i = 0; i < cells.length; i++) {
      const r = r0 + cells[i][0];
      const c = c0 + cells[i][1];
      if (r < 0 || c < 0 || r >= N || c >= N) return false;
      if (S.board[r * N + c] !== null) return false;
    }
    return true;
  }

  function fitsAnywhere(shapeIdx) {
    const cells = SHAPES[shapeIdx].c;
    for (let r = 0; r < N; r++) {
      for (let c = 0; c < N; c++) {
        if (canPlace(cells, r, c)) return true;
      }
    }
    return false;
  }

  function canPlaceOn(board, cells, r0, c0) {
    for (let i = 0; i < cells.length; i++) {
      const r = r0 + cells[i][0];
      const c = c0 + cells[i][1];
      if (r < 0 || c < 0 || r >= N || c >= N) return false;
      if (board[r * N + c] !== null) return false;
    }
    return true;
  }

  /** Setzt einen Block auf einer Kopie und räumt volle Reihen/Spalten. */
  function simulatedPlacement(board, cells, r0, c0) {
    const next = board.slice();
    for (let i = 0; i < cells.length; i++) {
      next[(r0 + cells[i][0]) * N + (c0 + cells[i][1])] = 1;
    }

    const clear = new Set();
    for (let r = 0; r < N; r++) {
      let full = true;
      for (let c = 0; c < N; c++) {
        if (next[r * N + c] === null) { full = false; break; }
      }
      if (full) for (let c = 0; c < N; c++) clear.add(r * N + c);
    }
    for (let c = 0; c < N; c++) {
      let full = true;
      for (let r = 0; r < N; r++) {
        if (next[r * N + c] === null) { full = false; break; }
      }
      if (full) for (let r = 0; r < N; r++) clear.add(r * N + c);
    }
    clear.forEach((idx) => { next[idx] = null; });
    return next;
  }

  /**
   * Fairness-Nachweis: Sucht eine konkrete Reihenfolge, in der alle drei
   * Steine nacheinander gelegt werden können (Räumungen eingerechnet).
   * Jeder gefundene Ablauf ist ein Beweis, dass der Tray lösbar ist.
   * Findet die Suche keinen Ablauf, wird einfach ein neuer Tray erzeugt.
   *
   * Bewusst als schnelle, randomisierte Zeugen-Suche umgesetzt: Bei fast
   * vollem Feld gibt es nur wenige Kandidaten, bei leerem Feld klappt fast
   * jede Reihenfolge – der erste Treffer kommt praktisch sofort.
   */
  function trayIsSolvable(shapeIdxs) {
    const TRIALS = 220;

    function placementsFor(board, shapeIdx) {
      const cells = SHAPES[shapeIdx].c;
      const out = [];
      for (let r = 0; r < N; r++) {
        for (let c = 0; c < N; c++) {
          if (canPlaceOn(board, cells, r, c)) out.push([r, c]);
        }
      }
      return out;
    }

    for (let trial = 0; trial < TRIALS; trial++) {
      let board = S.board.slice();
      let remaining = [0, 1, 2];
      let ok = true;

      while (remaining.length) {
        let bestIdx = -1;
        let bestOptions = null;

        for (let i = 0; i < remaining.length; i++) {
          const options = placementsFor(board, shapeIdxs[remaining[i]]);
          if (!options.length) { ok = false; break; }
          if (!bestOptions || options.length < bestOptions.length) {
            bestOptions = options;
            bestIdx = i;
          }
        }
        if (!ok) break;

        const shape = shapeIdxs[remaining[bestIdx]];
        const pick = bestOptions[Math.floor(Math.random() * bestOptions.length)];
        board = simulatedPlacement(board, SHAPES[shape].c, pick[0], pick[1]);
        remaining = remaining.filter((v, i) => i !== bestIdx);
      }

      if (ok) return true;
    }
    return false;
  }

  function randomShapeIndex() {
    let v = Math.random() * SHAPE_WEIGHT;
    for (let i = 0; i < SHAPES.length; i++) {
      v -= SHAPES[i].w;
      if (v <= 0) return i;
    }
    return 0;
  }

  function makePiece(shapeIdx) {
    return {
      shape: typeof shapeIdx === 'number' ? shapeIdx : randomShapeIndex(),
      color: Math.floor(Math.random() * COLORS),
      used: false,
    };
  }

  function comboMultiplier() {
    return 1 + Math.min(Math.max(0, S.streak - 1), COMBO_MAX - 1) * COMBO_STEP;
  }

  // ------------------------------------------------------------------ Rendering

  function buildBoard() {
    const board = $('blast-board');
    board.innerHTML = '';
    S.cells = [];
    const frag = document.createDocumentFragment();
    for (let i = 0; i < N * N; i++) {
      const el = document.createElement('div');
      el.className = 'blast-cell';
      el.dataset.idx = String(i);
      S.cells.push(el);
      frag.appendChild(el);
    }
    board.appendChild(frag);
  }

  function renderBoard() {
    for (let i = 0; i < N * N; i++) {
      const v = S.board[i];
      S.cells[i].className = 'blast-cell' + (v === null ? '' : ' c' + v);
    }
  }

  function renderTray() {
    const tray = $('blast-tray');
    tray.innerHTML = '';

    S.pieces.forEach((piece, slot) => {
      const slotEl = document.createElement('div');
      slotEl.className = 'blast-slot' + (piece.used ? ' is-used' : '');
      slotEl.dataset.slot = String(slot);
      slotEl.setAttribute('role', 'button');
      slotEl.setAttribute('tabindex', '0');
      slotEl.setAttribute('aria-label', 'Block ' + (slot + 1));

      const cells = SHAPES[piece.shape].c;
      let maxR = 0, maxC = 0;
      cells.forEach(([r, c]) => { if (r > maxR) maxR = r; if (c > maxC) maxC = c; });

      const grid = document.createElement('div');
      grid.className = 'blast-piece';
      grid.style.gridTemplateColumns = 'repeat(' + (maxC + 1) + ', var(--blast-mini, 18px))';
      grid.style.gridTemplateRows = 'repeat(' + (maxR + 1) + ', var(--blast-mini, 18px))';

      const filled = new Set(cells.map(([r, c]) => r * 100 + c));
      for (let r = 0; r <= maxR; r++) {
        for (let c = 0; c <= maxC; c++) {
          const mini = document.createElement('div');
          mini.className = 'blast-mini';
          if (filled.has(r * 100 + c)) mini.classList.add('is-block', 'c' + piece.color);
          grid.appendChild(mini);
        }
      }
      slotEl.appendChild(grid);
      tray.appendChild(slotEl);
    });

    updateSlotClasses();
    updateHint();
  }

  function updateSlotClasses() {
    document.querySelectorAll('#blast-tray .blast-slot').forEach((el) => {
      const slot = parseInt(el.dataset.slot, 10);
      const piece = S.pieces[slot];
      el.classList.toggle('is-selected', slot === S.selected);
      el.classList.toggle('is-used', !piece || piece.used);
    });
  }

  function updateHud() {
    $('blast-score').textContent = fmt(S.score);
    $('blast-best').textContent = fmt(S.best);
    $('blast-lines').textContent = fmt(S.lines);

    const mult = comboMultiplier();
    const combo = S.streak >= 2 ? '×' + mult.toFixed(2).replace(/0+$/, '').replace(/\.$/, '') : '–';
    $('blast-combo').textContent = combo;

    const badge = $('blast-combo-badge');
    badge.hidden = S.streak < 2;
    if (S.streak >= 2) badge.textContent = 'Combo ' + combo;
  }

  function updateHint() {
    const hint = $('blast-hint');
    if (S.finished) {
      hint.textContent = 'Runde beendet – starte ein neues Spiel!';
      return;
    }
    if (S.selected >= 0) {
      hint.textContent = 'Block ausgewählt – tippe auf das Zielfeld oder ziehe den Block dorthin.';
      return;
    }
    if (!S.pieces.some((p) => !p.used)) {
      hint.textContent = 'Alle Blöcke gesetzt – gleich kommen neue!';
      return;
    }
    hint.textContent = 'Wähle unten einen Block und tippe auf das Spielfeld.';
  }

  function updateButtons() {
    $('blast-finish').disabled = !S.started || S.finished || S.piecesPlaced === 0;
  }

  // ------------------------------------------------------------------ Vorschau

  function ghostIndices(cells, r0, c0) {
    const out = [];
    for (let i = 0; i < cells.length; i++) {
      const r = r0 + cells[i][0];
      const c = c0 + cells[i][1];
      if (r >= 0 && c >= 0 && r < N && c < N) out.push(r * N + c);
    }
    return out;
  }

  function shapeDims(cells) {
    let maxR = 0, maxC = 0;
    cells.forEach(([r, c]) => { if (r > maxR) maxR = r; if (c > maxC) maxC = c; });
    return { rows: maxR + 1, cols: maxC + 1 };
  }

  /** Standard-Anker: erstes (immer gefülltes) Feld der Form. */
  function defaultAnchor(slot) {
    const cells = shapeOf(slot);
    return cells ? cells[0] : [0, 0];
  }

  /**
   * Ankerzelle beim Ziehen: Die Zelle des Steins unter dem Finger.
   * Dadurch landet exakt diese Zelle im Feld unter dem Finger – kein
   * versetzter Geist mehr, besonders wichtig auf dem Handy.
   */
  function anchorFromPointer(slot, slotEl, x, y) {
    const cells = shapeOf(slot);
    if (!cells) return [0, 0];
    const mini = document.elementFromPoint(x, y);
    const miniEl = mini && mini.closest ? mini.closest('.blast-mini') : null;
    const grid = miniEl && miniEl.parentElement;
    if (miniEl && grid && slotEl.contains(miniEl)) {
      const cols = shapeDims(cells).cols;
      const index = Array.prototype.indexOf.call(grid.children, miniEl);
      if (index >= 0 && cols > 0) {
        const r = Math.floor(index / cols);
        const c = index % cols;
        const filled = cells.some(([cr, cc]) => cr === r && cc === c);
        if (filled) return [r, c];
      }
    }
    return cells[0];
  }

  function showGhost(slot, r0, c0) {
    clearGhost();
    const cells = shapeOf(slot);
    if (!cells) return;
    const ok = canPlace(cells, r0, c0);
    const cls = ok ? 'is-ghost' : 'is-ghost-bad';
    const idxs = ghostIndices(cells, r0, c0);
    idxs.forEach((idx) => {
      S.cells[idx].classList.add(cls);
      S.ghostCells.push(idx);
    });
  }

  function clearGhost() {
    S.ghostCells.forEach((idx) => {
      S.cells[idx].classList.remove('is-ghost', 'is-ghost-bad');
    });
    S.ghostCells = [];
  }

  function cellFromPoint(x, y) {
    const el = document.elementFromPoint(x, y);
    if (!el || !el.closest) return null;
    const cell = el.closest('.blast-cell');
    if (!cell || !cell.closest('#blast-board')) return null;
    const idx = parseInt(cell.dataset.idx, 10);
    if (!Number.isFinite(idx)) return null;
    return { idx: idx, r: Math.floor(idx / N), c: idx % N };
  }

  /**
   * Zielzelle unter dem schwebenden Block. Der Block ist bewusst über den
   * Finger gehoben, damit dieser das Ziel nicht verdeckt; Geist und Abwurf
   * müssen deshalb derselben sichtbaren Position folgen wie der Block.
   */
  function cellFromFloating(drag) {
    if (!drag.floating || drag.left === null || drag.top === null) return null;
    const x = drag.left + drag.anchor[1] * DRAG_STEP + 12;
    const y = drag.top + drag.anchor[0] * DRAG_STEP + 12;
    return cellFromPoint(x, y);
  }

  /** Zelle aus einem Klick/Ereignis – bevorzugt das direkte Ziel. */
  function cellFromEvent(e) {
    const target = e.target && e.target.closest ? e.target.closest('.blast-cell') : null;
    if (target && target.closest('#blast-board')) {
      const idx = parseInt(target.dataset.idx, 10);
      if (Number.isFinite(idx)) return { idx: idx, r: Math.floor(idx / N), c: idx % N };
    }
    return cellFromPoint(e.clientX, e.clientY);
  }

  // ------------------------------------------------------------------ Platzieren

  // ------------------------------------------------------------ Server-Züge

  async function blastPost(data) {
    try {
      return await P.post('/blockblast-move.php', data);
    } catch (e) {
      return { ok: false, error: 'Netzwerkfehler – Zug nicht gesendet.' };
    }
  }

  function shakeBoard() {
    const board = $('blast-board');
    board.classList.remove('is-shake');
    void board.offsetWidth;
    board.classList.add('is-shake');
    setTimeout(() => board.classList.remove('is-shake'), 260);
  }

  /**
   * Serverzustand übernehmen und darstellen (Brett, Tray, Score, Ende).
   * opts.stage  = Brett nach dem Setzen, vor dem Räumen (für die Animation)
   * opts.placed = Indizes der gerade gesetzten Zellen (Pop-Animation)
   */
  function applyServerState(res, opts) {
    opts = opts || {};
    const cleared = Array.isArray(res.cleared) ? res.cleared : [];

    const realBoard = (res.board || []).map(function (v) { return v === null ? null : parseInt(v, 10); });
    if (realBoard.length !== N * N) realBoard.length = N * N;
    for (let i = 0; i < N * N; i++) if (realBoard[i] === undefined) realBoard[i] = null;

    S.pieces = (res.tray || []).map(function (p) {
      return { shape: p.shape, color: p.color, used: !!p.used };
    });
    while (S.pieces.length < 3) S.pieces.push({ shape: 0, color: 0, used: true });

    S.score = parseInt(res.score, 10) || 0;
    S.lines = parseInt(res.lines, 10) || 0;
    S.streak = parseInt(res.streak, 10) || 0;
    S.maxClear = parseInt(res.max_clear, 10) || 0;
    S.piecesPlaced = parseInt(res.pieces, 10) || 0;

    renderTray();
    updateHud();
    updateButtons();
    updateHint();

    const finishVisuals = function () {
      S.busy = false;
      if (opts.showGain && cleared.length && res.gained > 0) {
        showFloat('+' + fmt(res.gained));
      }
      if (res.status === 'finished' && !S.finished) {
        P.toast('Kein Block passt mehr – die Runde ist vorbei!', 'info');
        finishRound('gameover');
      }
    };

    // Mit Animation: erst das Brett nach dem Setzen zeigen (farbige Blöcke),
    // dann räumen. Ohne diesen Zwischenschritt wäre die Räum-Animation
    // unsichtbar, weil die Zellen schon leer sind.
    if (opts.stage && cleared.length) {
      S.busy = true;
      S.board = opts.stage;
      renderBoard();
      (opts.placed || []).forEach(function (idx) {
        if (S.cells[idx]) S.cells[idx].classList.add('is-drop');
      });
      cleared.forEach(function (idx) {
        if (S.cells[idx]) S.cells[idx].classList.add('is-clearing');
      });
      blastDust(cleared);

      setTimeout(function () {
        S.board = realBoard;
        renderBoard();
        finishVisuals();
      }, P.motionMs ? P.motionMs(GAME_KEY, 330, 80) : 330);
      return;
    }

    S.board = realBoard;
    renderBoard();
    (opts.placed || []).forEach(function (idx) {
      if (S.cells[idx]) S.cells[idx].classList.add('is-drop');
    });
    if (cleared.length) blastDust(cleared);
    finishVisuals();
  }

  /** Block setzen – Gäste lokal, angemeldete Spieler über den Server. */
  function tryPlace(slot, r0, c0) {
    if (!S.started || S.finished || S.busy) return false;
    const piece = S.pieces[slot];
    if (!piece || piece.used) return false;

    if (!canPlace(SHAPES[piece.shape].c, r0, c0)) {
      shakeBoard();
      return false;
    }
    if (P.isGuest) return localPlace(slot, r0, c0);

    clearGhost();
    S.selected = -1;
    serverPlace(slot, r0, c0);
    return true;
  }

  async function serverPlace(slot, r0, c0) {
    S.busy = true;
    updateSlotClasses();

    // Zwischenstand für die Animation: Brett inkl. des neuen Blocks.
    const piece = S.pieces[slot];
    const cells = SHAPES[piece.shape].c;
    const stage = S.board.slice();
    const placed = [];
    cells.forEach(function (off) {
      const idx = (r0 + off[0]) * N + (c0 + off[1]);
      stage[idx] = piece.color;
      placed.push(idx);
    });

    const res = await blastPost({ token: S.token, slot: slot, r: r0, c: c0 });
    if (!res || !res.ok) {
      S.busy = false;
      updateSlotClasses();
      P.toast((res && res.error) || 'Zug konnte nicht gesendet werden.', 'error');
      // Zustand neu laden, damit Brett und Server wieder übereinstimmen
      if (S.token) {
        const fresh = await blastPost({ token: S.token, slot: -1 });
        if (fresh && fresh.ok) applyServerState(fresh);
      }
      return;
    }
    applyServerState(res, { stage: stage, placed: placed, showGain: true });
  }

  function localPlace(slot, r0, c0) {
    if (!S.started || S.finished || S.busy) return false;
    const piece = S.pieces[slot];
    if (!piece || piece.used) return false;

    const cells = SHAPES[piece.shape].c;
    if (!canPlace(cells, r0, c0)) {
      shakeBoard();
      return false;
    }

    clearGhost();
    S.busy = true;
    S.selected = -1;

    // Block setzen
    const placedIdx = [];
    cells.forEach(([dr, dc]) => {
      const idx = (r0 + dr) * N + (c0 + dc);
      S.board[idx] = piece.color;
      placedIdx.push(idx);
    });
    piece.used = true;
    S.piecesPlaced++;
    S.score += cells.length * 2;

    renderBoard();
    placedIdx.forEach((idx) => S.cells[idx].classList.add('is-drop'));
    updateSlotClasses();

    // Volle Reihen & Spalten finden
    const fullRows = [];
    const fullCols = [];
    for (let r = 0; r < N; r++) {
      let full = true;
      for (let c = 0; c < N; c++) {
        if (S.board[r * N + c] === null) { full = false; break; }
      }
      if (full) fullRows.push(r);
    }
    for (let c = 0; c < N; c++) {
      let full = true;
      for (let r = 0; r < N; r++) {
        if (S.board[r * N + c] === null) { full = false; break; }
      }
      if (full) fullCols.push(c);
    }

    const clearedSet = new Set();
    fullRows.forEach((r) => {
      for (let c = 0; c < N; c++) clearedSet.add(r * N + c);
    });
    fullCols.forEach((c) => {
      for (let r = 0; r < N; r++) clearedSet.add(r * N + c);
    });

    const lineCount = fullRows.length + fullCols.length;

    if (lineCount > 0) {
      S.streak++;
      S.lines += lineCount;
      if (lineCount > S.maxClear) S.maxClear = lineCount;

      const mult = comboMultiplier();
      const gained = Math.round(
        lineCount * 100 * mult +
        Math.max(0, lineCount - 1) * 75 +
        clearedSet.size * 5
      );
      S.score += gained;

      // Zustand sofort leeren, DOM für die Animation stehen lassen
      clearedSet.forEach((idx) => { S.board[idx] = null; S.cells[idx].classList.add('is-clearing'); });
      blastDust(Array.from(clearedSet));
      showFloat('+' + fmt(gained));
    } else {
      S.streak = 0;
    }

    updateHud();
    updateButtons();
    updateHint();

    const gen = S.gen;
    const delay = lineCount > 0
      ? (P.motionMs ? P.motionMs(GAME_KEY, 320, 80) : 320)
      : (P.motionMs ? P.motionMs(GAME_KEY, 160, 50) : 160);
    setTimeout(() => {
      if (gen !== S.gen) return;
      renderBoard();
      S.busy = false;

      if (!S.pieces.some((p) => !p.used)) refillTray();

      updateHint();
      if (!S.finished && !S.pieces.some((p) => !p.used && fitsAnywhere(p.shape))) {
        gameOver();
        return;
      }

      saveSoon();
    }, delay);

    return true;
  }

  function showFloat(text) {
    const layer = $('blast-floats');
    const el = document.createElement('div');
    el.className = 'blast-float';
    el.textContent = text;
    layer.appendChild(el);
    setTimeout(() => el.remove(), P.motionMs ? P.motionMs(GAME_KEY, 950, 220) : 950);
  }

  // ------------------------------------------------------------------ Tray

  function emptyCells() {
    let n = 0;
    for (let i = 0; i < S.board.length; i++) if (S.board[i] === null) n++;
    return n;
  }

  function refillTray() {
    let pieces = null;

    // Fairness: Nur Trays ausgeben, für die eine vollständige Lösung
    // (alle drei Steine, in irgendeiner Reihenfolge) existiert.
    for (let attempt = 0; attempt < 40 && !pieces; attempt++) {
      const candidate = [makePiece(), makePiece(), makePiece()];
      if (!trayIsSolvable(candidate.map((p) => p.shape))) continue;
      pieces = candidate;
    }

    // Notfall: drei Einzelfelder sind immer dann legbar, wenn noch drei
    // freie Felder existieren. So entsteht kein unfairer Tray durch Pech.
    if (!pieces && emptyCells() >= 3) {
      pieces = [makePiece(0), makePiece(0), makePiece(0)];
    }

    S.pieces = pieces || [makePiece(0), makePiece(0), makePiece(0)];
    S.selected = -1;
    renderTray();
  }

  function selectSlot(slot) {
    if (S.finished || S.busy) return;
    const piece = S.pieces[slot];
    if (!piece || piece.used) return;

    S.selected = slot;
    updateSlotClasses();
    updateHint();
  }

  // ------------------------------------------------------------------ Runde

  function loadBest() {
    if (!P.isGuest) {
      S.best = S.serverBest;
      return;
    }
    try { S.best = parseInt(localStorage.getItem(BEST_KEY) || '0', 10) || 0; }
    catch (e) { S.best = 0; /* ignore */ }
  }

  /** Vom Server gelieferten Bestwert übernehmen (nach der Wertung). */
  function applyBest(best) {
    const value = parseInt(best, 10);
    if (Number.isFinite(value) && value >= 0) S.serverBest = value;
    loadBest();
    updateHud();
  }

  function updateBest() {
    // Gäste führen ihren Bestwert lokal. Bei eingeloggten Nutzern kommt er
    // ausschließlich aus der serverseitigen Wertung.
    if (P.isGuest && S.score > S.best) {
      S.best = S.score;
      try { localStorage.setItem(BEST_KEY, String(S.best)); } catch (e) { /* ignore */ }
    }
  }

  function gameOver() {
    if (S.finished) return;
    P.toast('Kein Block passt mehr – die Runde ist vorbei!', 'info');
    finishRound('gameover');
  }

  async function finishRound(reason) {
    if (S.finished) return;
    S.finished = true;
    S.busy = true;
    S.selected = -1;
    clearGhost();
    stopTimer();
    P.clearSave(GAME_KEY).catch(() => {});
    updateButtons();
    updateHint();
    updateBest();
    updateHud();

    let awarded = null;
    const token = S.token;
    if (token) {
      // Score, Reihen und Räumung stammen aus dem Serverzustand.
      awarded = await P.submitResult(token, {});
      S.token = null;
    }

    if (awarded) applyBest(awarded.best);

    let note = '';
    if (P.isGuest) {
      note = Result.guestNote({ localBest: true });
    } else if (!token) {
      note = 'Diese Runde lief ohne Serverprüfung – keine Punkte.';
    } else if (!awarded) {
      note = 'Die Wertung konnte nicht gespeichert werden.';
    }

    Result.show({
      gameKey: GAME_KEY,
      tone: reason === 'gameover' ? 'loss' : 'neutral',
      title: reason === 'gameover' ? 'Kein Platz mehr!' : 'Runde beendet',
      subtitle: reason === 'gameover'
        ? 'Keiner deiner Blöcke passt mehr aufs Feld.'
        : 'Deine Runde ist abgeschlossen.',
      stats: [
        { label: 'Score', value: fmt(S.score) },
        { label: 'Reihen', value: fmt(S.lines) },
        { label: 'Zeit', value: P.formatTime(S.duration) },
      ],
      rewardHtml: Result.rewardHtml(awarded),
      note: note,
      quickStart: P.isGuest || !!awarded,
      quickStartDelay: 350,
      quickStartReducedDelay: 90,
      actions: [{ label: 'Neues Spiel', variant: 'primary', onClick: () => startGame() }],
    });
  }

  /** Mobil: Brett beim Rundenstart direkt unter der Navigation zeigen. */
  function revealBoardOnMobile() {
    if (!window.matchMedia || !window.matchMedia('(max-width: 760px)').matches) return;
    const wrap = document.querySelector('.blast-board-wrap');
    if (!wrap) return;
    const nav = document.querySelector('.navbar');
    const navH = nav ? nav.getBoundingClientRect().height : 0;
    const max = Math.max(0, document.documentElement.scrollHeight - window.innerHeight);
    const top = wrap.getBoundingClientRect().top + window.scrollY - navH - 12;
    // Sofort statt über scroll-behavior:smooth, damit das Brett beim Start
    // nicht sichtbar nachrutscht (und Drag-Koordinaten stabil bleiben).
    const html = document.documentElement;
    const prevBehavior = html.style.scrollBehavior;
    html.style.scrollBehavior = 'auto';
    window.scrollTo(0, Math.min(max, Math.max(0, top)));
    html.style.scrollBehavior = prevBehavior;
  }

  async function startGame() {
    if (P.hideStartGate) P.hideStartGate();
    if (S.saveTimerId) { clearTimeout(S.saveTimerId); S.saveTimerId = null; }
    stopTimer();
    P.clearSave(GAME_KEY).catch(() => {});

    S.board = new Array(N * N).fill(null);
    S.gen++;
    const gen = S.gen;
    S.selected = -1;
    S.score = 0;
    S.lines = 0;
    S.streak = 0;
    S.maxClear = 0;
    S.piecesPlaced = 0;
    S.duration = 0;
    S.started = true;
    S.finished = false;
    S.pieces = [];
    S.busy = true;
    S.token = null;

    Result.hide();
    clearBlastFx();

    renderBoard();
    renderTray();
    updateHud();
    updateButtons();
    updateHint();

    if (P.isGuest) {
      S.busy = false;
      refillTray();
      updateButtons();
      startTimer();
      saveSoon();
      revealBoardOnMobile();
      return;
    }

    // Angemeldet: Server erzeugt Brett und Tray.
    const token = await P.startSession(GAME_KEY, 'medium');
    if (gen !== S.gen) return;
    if (!token) {
      S.busy = false;
      updateButtons();
      return;
    }
    S.token = token;

    const res = await blastPost({ token: token, slot: -1 });
    if (gen !== S.gen) return;
    if (!res || !res.ok) {
      S.busy = false;
      updateButtons();
      P.toast((res && res.error) || 'Spielstand konnte nicht geladen werden.', 'error');
      return;
    }

    applyServerState(res);
    startTimer();
    saveSoon();
    revealBoardOnMobile();
  }

  /** Gespeicherte Server-Runde fortsetzen (Token aus dem Spielstand). */
  async function resumeServer(token) {
    const res = await blastPost({ token: token, slot: -1 });
    if (!res || !res.ok || res.status !== 'active') {
      P.clearSave(GAME_KEY).catch(() => {});
      P.toast('Die gespeicherte Runde ist nicht mehr aktiv – neues Spiel.', 'info');
      return false;
    }

    S.gen++;
    S.board = new Array(N * N).fill(null);
    S.pieces = [];
    S.score = 0;
    S.lines = 0;
    S.streak = 0;
    S.maxClear = 0;
    S.piecesPlaced = 0;
    S.duration = 0;
    S.started = true;
    S.finished = false;
    S.selected = -1;
    S.busy = false;
    S.token = token;

    Result.hide();

    applyServerState(res);
    startTimer();
    saveSoon();
    revealBoardOnMobile();
    return true;
  }

  // ------------------------------------------------------------------ Timer & Speichern

  function startTimer() {
    stopTimer();
    S.timerId = setInterval(() => {
      if (!S.started || S.finished || document.hidden || Result.isOpen()) return;
      S.duration++;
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
    S.saveTimerId = setTimeout(saveNow, 700);
  }

  function saveNow() {
    if (!S.started || S.finished) return;

    // Angemeldet: nur den Session-Token merken, den Rest führt der Server.
    if (!P.isGuest) {
      if (!S.token) return;
      P.saveGame(GAME_KEY, { v: 2, token: S.token, started: true, finished: false, score: S.score }).catch(() => {});
      return;
    }

    const state = {
      v: 1,
      started: true,
      finished: false,
      score: S.score,
      lines: S.lines,
      streak: S.streak,
      maxClear: S.maxClear,
      piecesPlaced: S.piecesPlaced,
      duration: S.duration,
      board: S.board.slice(),
      pieces: S.pieces.map((p) => ({ s: p.shape, c: p.color, u: p.used })),
    };
    P.saveGame(GAME_KEY, state).catch(() => {});
  }

  // ------------------------------------------------------------------ Events

  const trayEl = $('blast-tray');
  const boardEl = $('blast-board');

  trayEl.addEventListener('pointerdown', (e) => {
    const slotEl = e.target.closest('.blast-slot');
    if (!slotEl || S.finished || S.busy) return;
    const slot = parseInt(slotEl.dataset.slot, 10);
    if (!S.pieces[slot] || S.pieces[slot].used) return;

    selectSlot(slot);
    if (S.selected !== slot) return; // gerade abgewählt

    S.drag = {
      slot: slot,
      el: slotEl,
      startX: e.clientX,
      startY: e.clientY,
      moved: false,
      floating: null,
      left: null,
      top: null,
      target: null,
      anchor: anchorFromPointer(slot, slotEl, e.clientX, e.clientY),
    };
    try { slotEl.setPointerCapture(e.pointerId); } catch (err) { /* optional */ }
    e.preventDefault();
  });

  document.addEventListener('pointermove', (e) => {
    const drag = S.drag;
    if (!drag) return;
    if (!drag.moved) {
      if (Math.hypot(e.clientX - drag.startX, e.clientY - drag.startY) < 8) return;
      drag.moved = true;
      drag.floating = buildFloatingPiece(drag.slot);
      root.appendChild(drag.floating);
      // Größe einmal messen – die Position wird pro Move geklemmt.
      drag.fw = drag.floating.offsetWidth;
      drag.fh = drag.floating.offsetHeight;
    }

    if (drag.floating) {
      // Der Stein schwebt bewusst über dem Finger, damit der Finger die
      // Zielzelle nicht verdeckt, und bleibt an den Rändern im Bild.
      const left = e.clientX - (drag.anchor[1] * DRAG_STEP + 12);
      const top = e.clientY - (drag.anchor[0] * DRAG_STEP + 12) - DRAG_LIFT;
      const maxLeft = Math.max(4, window.innerWidth - drag.fw - 4);
      const maxTop = Math.max(4, window.innerHeight - drag.fh - 4);
      drag.left = Math.min(Math.max(4, left), maxLeft);
      drag.top = Math.min(Math.max(4, top), maxTop);
      drag.floating.style.left = drag.left + 'px';
      drag.floating.style.top = drag.top + 'px';
    }

    const cell = cellFromFloating(drag);
    if (cell) {
      const r0 = cell.r - drag.anchor[0];
      const c0 = cell.c - drag.anchor[1];
      drag.target = [r0, c0];
      showGhost(drag.slot, r0, c0);
    } else {
      drag.target = null;
      clearGhost();
    }
  });

  document.addEventListener('pointerup', (e) => {
    const drag = S.drag;
    if (!drag) return;
    S.drag = null;

    if (drag.floating) drag.floating.remove();
    clearGhost();

    if (drag.moved && drag.target) {
      // Exakt dort ablegen, wo der schwebende Block zuletzt simuliert wurde.
      tryPlace(drag.slot, drag.target[0], drag.target[1]);
    }
  });

  document.addEventListener('pointercancel', () => {
    if (S.drag && S.drag.floating) S.drag.floating.remove();
    S.drag = null;
    clearGhost();
  });

  function buildFloatingPiece(slot) {
    const piece = S.pieces[slot];
    const cells = SHAPES[piece.shape].c;
    let maxR = 0, maxC = 0;
    cells.forEach(([r, c]) => { if (r > maxR) maxR = r; if (c > maxC) maxC = c; });

    const el = document.createElement('div');
    el.className = 'blast-piece blast-drag';
    el.style.gridTemplateColumns = 'repeat(' + (maxC + 1) + ', 24px)';
    el.style.gridTemplateRows = 'repeat(' + (maxR + 1) + ', 24px)';
    el.style.position = 'fixed';
    el.style.left = '0px';
    el.style.top = '0px';
    el.style.zIndex = '300';
    el.style.pointerEvents = 'none';
    el.style.filter = 'drop-shadow(0 10px 18px rgba(0,0,0,.55))';

    const filled = new Set(cells.map(([r, c]) => r * 100 + c));
    for (let r = 0; r <= maxR; r++) {
      for (let c = 0; c <= maxC; c++) {
        const mini = document.createElement('div');
        mini.className = 'blast-mini';
        if (filled.has(r * 100 + c)) {
          mini.classList.add('is-block', 'c' + piece.color);
          mini.style.width = '24px';
          mini.style.height = '24px';
          mini.style.borderRadius = '5px';
        }
        el.appendChild(mini);
      }
    }
    return el;
  }

  // Hover-Vorschau (Desktop, ohne Ziehen)
  boardEl.addEventListener('pointermove', (e) => {
    if (S.drag || S.selected < 0 || S.busy || S.finished) return;
    const cell = cellFromPoint(e.clientX, e.clientY);
    if (!cell) return;
    const anchor = defaultAnchor(S.selected);
    showGhost(S.selected, cell.r - anchor[0], cell.c - anchor[1]);
  });

  boardEl.addEventListener('pointerleave', () => {
    if (!S.drag) clearGhost();
  });

  boardEl.addEventListener('click', (e) => {
    if (S.selected < 0 || S.busy || S.finished) return;
    const cell = cellFromEvent(e);
    if (!cell) return;
    const anchor = defaultAnchor(S.selected);
    tryPlace(S.selected, cell.r - anchor[0], cell.c - anchor[1]);
  });

  trayEl.addEventListener('click', (e) => {
    const slotEl = e.target.closest('.blast-slot');
    if (!slotEl) return;
    const slot = parseInt(slotEl.dataset.slot, 10);
    selectSlot(slot);
  });

  trayEl.addEventListener('keydown', (e) => {
    const slotEl = e.target.closest('.blast-slot');
    if (!slotEl) return;
    if (e.key === 'Enter' || e.key === ' ') {
      e.preventDefault();
      selectSlot(parseInt(slotEl.dataset.slot, 10));
    }
  });

  document.addEventListener('keydown', (e) => {
    if (Result.isOpen()) return;
    if (e.key === 'Escape') {
      S.selected = -1;
      updateSlotClasses();
      clearGhost();
      updateHint();
    }
  });

  document.addEventListener('visibilitychange', () => {
    if (document.hidden) saveNow();
  });

  $('blast-new').addEventListener('click', async () => {
    if (S.started && !S.finished && S.score > 0) {
      const ok = await P.confirm(
        'Aktuelle Runde verwerfen und ein neues Spiel starten?',
        { title: 'Neues Spiel', okLabel: 'Neu starten', cancelLabel: 'Weiter spielen' }
      );
      if (!ok) return;
    }
    startGame();
  });

  $('blast-finish').addEventListener('click', () => {
    if (S.piecesPlaced === 0) {
      P.toast('Setze zuerst mindestens einen Block.', 'info');
      return;
    }
    finishRound('manual');
  });

  // ------------------------------------------------------------------ Init

  function restore(state) {
    S.gen++;
    S.board = new Array(N * N).fill(null);
    if (Array.isArray(state.board) && state.board.length === N * N) {
      for (let i = 0; i < N * N; i++) {
        const v = state.board[i];
        S.board[i] = (typeof v === 'number' && v >= 0 && v < COLORS) ? v : null;
      }
    }

    S.score = Math.max(0, parseInt(state.score, 10) || 0);
    S.lines = Math.max(0, parseInt(state.lines, 10) || 0);
    S.streak = Math.max(0, parseInt(state.streak, 10) || 0);
    S.maxClear = Math.max(0, Math.min(6, parseInt(state.maxClear, 10) || 0));
    S.piecesPlaced = Math.max(0, parseInt(state.piecesPlaced, 10) || 0);
    S.duration = Math.max(0, parseInt(state.duration, 10) || 0);

    S.pieces = [];
    const list = Array.isArray(state.pieces) ? state.pieces : [];
    for (let i = 0; i < 3; i++) {
      const p = list[i] || {};
      const shape = parseInt(p.s, 10);
      const color = parseInt(p.c, 10);
      S.pieces.push({
        shape: Number.isFinite(shape) && shape >= 0 && shape < SHAPES.length ? shape : randomShapeIndex(),
        color: Number.isFinite(color) && color >= 0 && color < COLORS ? color : Math.floor(Math.random() * COLORS),
        used: !!p.u,
      });
    }

    S.started = true;
    S.finished = false;
    S.selected = -1;
    S.busy = false;

    Result.hide();

    renderBoard();

    if (!S.pieces.some((p) => !p.used)) refillTray();
    else renderTray();

    updateHud();
    updateButtons();
    updateHint();
    startTimer();
    saveSoon();
    revealBoardOnMobile();

    // Beim Wiederaufnehmen kann kein Block mehr passen (z. B. Tab direkt
    // nach dem Setzen geschlossen). Dann sofort die Runde beenden.
    if (!S.pieces.some((p) => !p.used && fitsAnywhere(p.shape))) gameOver();
  }

  (async function init() {
    buildBoard();
    const initialBest = parseInt(root.getAttribute('data-best') || '0', 10);
    if (Number.isFinite(initialBest) && initialBest >= 0) S.serverBest = initialBest;
    loadBest();
    updateHud();

    let resumed = false;
    try {
      const state = await P.loadGame(GAME_KEY);

      // Angemeldet: Runde liegt auf dem Server, der Token steht im Spielstand.
      if (state && state.v === 2 && state.token && !P.isGuest) {
        const go = await P.confirm(
          'Dein gespeichertes Block-Blast-Spiel wurde gefunden – fortsetzen?',
          { title: 'Spielstand gefunden', okLabel: 'Fortsetzen', cancelLabel: 'Neues Spiel' }
        );
        if (go) {
          resumed = await resumeServer(state.token);
        } else {
          P.clearSave(GAME_KEY).catch(() => {});
        }
      } else if (state && state.v === 1 && state.started && !state.finished && Array.isArray(state.board)) {
        if (P.isGuest) {
          const go = await P.confirm(
            'Dein gespeichertes Block-Blast-Spiel (Score: ' + fmt(state.score) + ') wurde gefunden – fortsetzen?',
            { title: 'Spielstand gefunden', okLabel: 'Fortsetzen', cancelLabel: 'Neues Spiel' }
          );
          if (go) {
            restore(state);
            resumed = true;
          } else {
            P.clearSave(GAME_KEY).catch(() => {});
          }
        } else {
          // Alter lokaler Spielstand ohne Server-Token: nicht mehr wertbar.
          P.clearSave(GAME_KEY).catch(() => {});
        }
      }
    } catch (err) { /* ohne Spielstand neu starten */ }

    if (!resumed) {
      if (P.startGate) P.startGate(startGame);
      else startGame();
    }
  })();
})();
