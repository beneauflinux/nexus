/**
 * NEXUS Arcade – Vier gewinnt 1v1 (gegen Freunde)
 * ============================================================================
 * Lobby, Polling, Aufgabe und Ergebnis kommen aus assets/js/versus.js; diese
 * Datei liefert nur das Vier-gewinnt-Brett (Steine, Gewinnlinie, Einwurfleiste).
 *
 * Der KI-Modus (game.js) bleibt unangetastet – hier wird nur der Modus
 * umgeschaltet und das 1v1-Brett gezeichnet.
 */
(function () {
  'use strict';

  const COLS = 7;
  const ROWS = 6;
  const CELLS = COLS * ROWS;

  const root = document.querySelector('.gp-connectfour');
  if (!root || !window.Versus) return;

  const dropbar = document.getElementById('cf-vs-dropbar');
  if (!dropbar || !document.getElementById('cf-mode-vs')) return;

  let cells = [];
  let drops = [];

  function index(row, col) { return row * COLS + col; }

  const WINDOWS = (function () {
    const out = [];
    const dirs = [[0, 1], [1, 0], [1, 1], [1, -1]];
    for (let r = 0; r < ROWS; r++) {
      for (let c = 0; c < COLS; c++) {
        dirs.forEach(function (d) {
          const er = r + 3 * d[0];
          const ec = c + 3 * d[1];
          if (er < 0 || er >= ROWS || ec < 0 || ec >= COLS) return;
          const line = [];
          for (let k = 0; k < 4; k++) line.push(index(r + k * d[0], c + k * d[1]));
          out.push(line);
        });
      }
    }
    return out;
  })();

  function winLineOf(board) {
    for (let i = 0; i < WINDOWS.length; i++) {
      const l = WINDOWS[i];
      const a = board.charAt(l[0]);
      if (a !== '.' && a === board.charAt(l[1]) && a === board.charAt(l[2]) && a === board.charAt(l[3])) return l;
    }
    return null;
  }

  function colFull(board, col) {
    return board.charAt(index(0, col)) !== '.';
  }

  function highlightColumn(col) {
    cells.forEach(function (cell) {
      cell.classList.toggle('is-hover-col', col >= 0 && Number(cell.dataset.col) === col);
    });
    drops.forEach(function (btn) {
      btn.classList.toggle('is-hover-col', col >= 0 && Number(btn.dataset.col) === col);
    });
  }

  function renderBoard(m, locked) {
    const board = String(m.board || '');
    const line = Array.isArray(m.win_line) ? m.win_line : winLineOf(board);

    versus.board.classList.toggle('cf-has-winner', m.status !== 'active');

    cells.forEach(function (cell, i) {
      const v = board.charAt(i) || '.';
      const filled = v !== '.';
      cell.classList.remove('is-hover-col');
      cell.classList.toggle('filled', filled);
      cell.classList.toggle('cf-win', !!(line && line.indexOf(i) !== -1));
      cell.classList.toggle('cf-last', m.last === i);

      const existing = cell.querySelector('.cf-stone');
      if (!filled) {
        if (existing) existing.remove();
      } else if (!existing) {
        const stone = document.createElement('span');
        stone.className = 'cf-stone ' + (v === 'X' ? 'cf-x' : 'cf-o');
        cell.appendChild(stone);
      }
      cell.setAttribute('aria-label', 'Spalte ' + ((i % COLS) + 1) + ', Reihe ' + (Math.floor(i / COLS) + 1) + ' – ' + (filled ? v : 'leer'));
    });

    drops.forEach(function (btn) { btn.disabled = locked; });
  }

  const versus = window.Versus.create({
    gameKey: 'connect-four',
    prefix: 'cf',
    root: root,
    moveKey: 'column',
    invalidMessage: 'Diese Spalte ist voll.',
    isLegal: function (m, col) {
      return !colFull(String(m.board || ''), col);
    },
    renderBoard: renderBoard,
  });

  if (!versus.board) return;
  cells = Array.prototype.slice.call(versus.board.querySelectorAll('.cf-cell'));
  drops = Array.prototype.slice.call(dropbar.querySelectorAll('.cf-drop'));
  if (cells.length !== CELLS) return;

  versus.board.addEventListener('click', function (e) {
    const cell = e.target.closest('.cf-cell');
    if (cell) versus.move(Number(cell.dataset.col));
  });
  versus.board.addEventListener('mouseover', function (e) {
    const cell = e.target.closest('.cf-cell');
    if (cell) highlightColumn(Number(cell.dataset.col));
  });
  versus.board.addEventListener('mouseleave', function () { highlightColumn(-1); });

  dropbar.addEventListener('click', function (e) {
    const btn = e.target.closest('.cf-drop');
    if (btn) versus.move(Number(btn.dataset.col));
  });
  dropbar.addEventListener('mouseover', function (e) {
    const btn = e.target.closest('.cf-drop');
    if (btn) highlightColumn(Number(btn.dataset.col));
  });
  dropbar.addEventListener('mouseleave', function () { highlightColumn(-1); });

  versus.start();
})();
