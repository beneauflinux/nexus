/**
 * NEXUS Arcade – gemeinsame Schach-Brettdarstellung
 * ============================================================================
 * Wird von game.js (Bot) und versus.js (1v1) genutzt:
 *   ChessUI.createBoard(el, { onSquare })  → { render(view), setFlip(), flip() }
 *   ChessUI.renderCaptured(el, list, colorOfCaptured)
 *   ChessUI.renderMoves(ol, emptyEl, moves, activePly)
 */
(function (global) {
  'use strict';

  const C = global.ChessCore;
  const GLYPH = { K: '♚', Q: '♛', R: '♜', B: '♝', N: '♞', P: '♟' };

  /**
   * Markup für eine Figur: bevorzugt das mitgelieferte SVG-Set (pieces.js),
   * fällt bei Fehlern auf das Unicode-Glyph zurück.
   */
  function pieceHtml(color, type) {
    const P = global.ChessPieces;
    if (P && typeof P.get === 'function') {
      const svg = P.get(color, type);
      if (svg) return svg;
    }
    return GLYPH[type] || '';
  }

  function createBoard(el, opts) {
    if (!el) return null;
    let flipped = false;
    let squares = [];

    function build() {
      el.innerHTML = '';
      squares = [];
      for (let v = 0; v < 64; v++) {
        const i = flipped ? 63 - v : v;
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'chess-sq';
        b.dataset.sq = String(i);
        b.addEventListener('click', function () { opts.onSquare(i); });
        el.appendChild(b);
        squares.push(b);
      }
      renderStatic();
    }

    function renderStatic() {
      squares.forEach(function (b, v) {
        const i = Number(b.dataset.sq);
        const r = C.rowOf(i), c = C.colOf(i);
        b.className = 'chess-sq ' + (((r + c) % 2 === 0) ? 'light' : 'dark');
        b.innerHTML = '';

        const vRow = flipped ? 7 - r : r;
        const vCol = flipped ? 7 - c : c;
        if (vRow === 7) {
          const f = document.createElement('span');
          f.className = 'chess-coord file';
          f.textContent = C.FILES[c];
          b.appendChild(f);
        }
        if (vCol === 0) {
          const rk = document.createElement('span');
          rk.className = 'chess-coord rank';
          rk.textContent = String(8 - r);
          b.appendChild(rk);
        }
        b.setAttribute('aria-label', C.squareName(i));
      });
    }

    /**
     * @param {object} view
     *   pos         Position (ChessCore.parseFen-Ergebnis)
     *   lastMove    { from, to } | null
     *   selected    Feldindex | -1
     *   targets     [{ to, capture }]
     *   checkSquare Feldindex | -1
     *   interactive bool
     */
    function render(view) {
      const v = view || {};
      const pos = v.pos;
      if (!pos) return;
      const targets = {};
      (v.targets || []).forEach(function (t) { targets[t.to] = !!t.capture; });

      el.classList.toggle('is-locked', !!v.locked);
      squares.forEach(function (b) {
        const i = Number(b.dataset.sq);
        const r = C.rowOf(i), c = C.colOf(i);
        let cls = 'chess-sq ' + (((r + c) % 2 === 0) ? 'light' : 'dark');

        if (v.lastMove && (v.lastMove.from === i || v.lastMove.to === i)) cls += ' last';
        if (v.selected === i) cls += ' selected';
        if (v.checkSquare === i) cls += ' check';
        if (targets[i] !== undefined) cls += ' target' + (targets[i] ? ' capture' : '');
        b.className = cls;

        // Koordinaten erhalten, alte Figur entfernen (render() läuft mehrfach)
        const coords = b.querySelectorAll('.chess-coord');
        const frag = document.createDocumentFragment();
        coords.forEach(function (co) { frag.appendChild(co); });
        const oldPiece = b.querySelector('.chess-piece');
        if (oldPiece) oldPiece.remove();

        const p = pos.board[i];
        if (p && p !== '.') {
          const span = document.createElement('span');
          span.className = 'chess-piece ' + C.colorOf(p);
          span.innerHTML = pieceHtml(C.colorOf(p), C.typeOf(p));
          b.appendChild(span);
          b.setAttribute('aria-label', C.squareName(i) + ' ' + C.colorOf(p) + ' ' + C.typeOf(p));
        } else {
          b.setAttribute('aria-label', C.squareName(i) + ' leer');
        }
        b.appendChild(frag);
      });
    }

    function setFlip(state) {
      flipped = !!state;
      build();
    }

    build();

    return {
      render: render,
      setFlip: setFlip,
      isFlipped: function () { return flipped; },
      toggleFlip: function () { setFlip(!flipped); },
      element: el,
    };
  }

  function renderCaptured(el, pieces, capturedColor) {
    if (!el) return;
    const list = pieces || [];
    const color = capturedColor === 'w' ? 'w' : 'b';
    el.innerHTML = '';
    list.forEach(function (p) {
      const s = document.createElement('span');
      s.className = 'chess-piece captured ' + color;
      s.innerHTML = pieceHtml(color, C.typeOf(p));
      el.appendChild(s);
    });
  }

  function renderMoves(ol, emptyEl, moves, activePly) {
    if (!ol) return;
    ol.innerHTML = '';
    const has = moves && moves.length;
    if (emptyEl) emptyEl.hidden = !!has;
    if (!has) return;
    for (let i = 0; i < moves.length; i += 2) {
      const li = document.createElement('li');
      const num = document.createElement('span');
      num.className = 'mnum';
      num.textContent = (i / 2 + 1) + '.';
      li.appendChild(num);

      [moves[i], moves[i + 1]].forEach(function (m, j) {
        const span = document.createElement('span');
        span.className = 'mv';
        if (m) {
          span.textContent = m.san || m;
          if (activePly !== undefined && activePly !== null && i + j === activePly) span.classList.add('current');
        }
        li.appendChild(span);
      });
      ol.appendChild(li);
    }
    ol.scrollTop = ol.scrollHeight;
  }

  // ------------------------------------------------------------ Zeit & Elo

  /** Zeitkategorie wie auf dem Server (Grundbedenkzeit entscheidet). */
  function timeCategory(baseSeconds) {
    const base = Number(baseSeconds) || 0;
    if (base < 180) return 'bullet';
    if (base < 600) return 'blitz';
    return 'rapid';
  }

  function timeCategoryLabel(category) {
    return { bullet: 'Bullet', blitz: 'Blitz', rapid: 'Schnellschach' }[category] || category;
  }

  /** "5+3" aus Sekunden. */
  function timeLabel(baseSeconds, incrementSeconds) {
    return Math.round((Number(baseSeconds) || 0) / 60) + '+' + (Number(incrementSeconds) || 0);
  }

  function timeControl(baseSeconds, incrementSeconds) {
    const base = Number(baseSeconds) || 0;
    const inc = Number(incrementSeconds) || 0;
    const category = timeCategory(base);
    return {
      base_seconds: base,
      increment_seconds: inc,
      category: category,
      category_label: timeCategoryLabel(category),
      label: timeLabel(base, inc),
    };
  }

  /** Millisekunden als m:ss (ab einer Stunde h:mm:ss). */
  function formatClock(ms) {
    const total = Math.max(0, Math.ceil((Number(ms) || 0) / 1000));
    const h = Math.floor(total / 3600);
    const m = Math.floor((total % 3600) / 60);
    const s = total % 60;
    const pad = function (n) { return n < 10 ? '0' + n : String(n); };
    return h > 0 ? h + ':' + pad(m) + ':' + pad(s) : m + ':' + pad(s);
  }

  /** Elo-Anzeigen ([data-chess-rating="bullet" …]) aktualisieren. */
  function updateRatings(ratings) {
    if (!ratings) return;
    ['bullet', 'blitz', 'rapid', 'overall'].forEach(function (key) {
      if (ratings[key] === undefined) return;
      document.querySelectorAll('[data-chess-rating="' + key + '"]').forEach(function (el) {
        el.textContent = String(Math.round(Number(ratings[key])));
      });
    });
    const games = ratings.games || {};
    Object.keys(games).forEach(function (key) {
      document.querySelectorAll('[data-chess-games="' + key + '"]').forEach(function (el) {
        const n = Number(games[key]) || 0;
        el.textContent = n === 1 ? '1 Partie' : n + ' Partien';
      });
    });
  }

  global.ChessUI = {
    GLYPH: GLYPH,
    pieceHtml: pieceHtml,
    createBoard: createBoard,
    renderCaptured: renderCaptured,
    renderMoves: renderMoves,
    timeCategory: timeCategory,
    timeCategoryLabel: timeCategoryLabel,
    timeLabel: timeLabel,
    timeControl: timeControl,
    formatClock: formatClock,
    updateRatings: updateRatings,
  };
})(typeof window !== 'undefined' ? window : globalThis);
