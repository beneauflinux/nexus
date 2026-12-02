/**
 * NEXUS Arcade – Tic-Tac-Toe 1v1 (gegen Freunde)
 * ============================================================================
 * Lobby, Einladungen, Polling, Aufgabe, Revanche und Ergebnispanel kommen aus
 * assets/js/versus.js; diese Datei zeichnet nur das 3×3-Brett.
 *
 * Der KI-Modus (game.js) bleibt unangetastet – hier wird nur der Modus
 * umgeschaltet und das 1v1-Brett gezeichnet.
 */
(function () {
  'use strict';

  const LINES = [
    [0, 1, 2], [3, 4, 5], [6, 7, 8],
    [0, 3, 6], [1, 4, 7], [2, 5, 8],
    [0, 4, 8], [2, 4, 6],
  ];

  const root = document.querySelector('.gp-tictactoe');
  if (!root || !window.Versus || !document.getElementById('ttt-mode-vs')) return;

  let cells = [];

  function winLine(board) {
    for (let i = 0; i < LINES.length; i++) {
      const l = LINES[i];
      const a = board.charAt(l[0]);
      if (a !== '.' && a === board.charAt(l[1]) && a === board.charAt(l[2])) return l;
    }
    return null;
  }

  function renderBoard(m, locked) {
    const board = String(m.board || '');
    const line = winLine(board);

    // Hover-Vorschau zeigt das eigene Symbol nur, wenn man am Zug ist.
    versus.board.dataset.turn = m.status === 'active' && m.my_turn ? m.my_symbol : '';

    cells.forEach(function (cell, i) {
      const v = board.charAt(i);
      const want = v === '.' ? null : (v === 'X' ? 'ttt-mark-x' : 'ttt-mark-o');
      const mark = cell.querySelector('.ttt-mark');

      if (want) {
        if (!mark || !mark.classList.contains(want)) {
          if (mark) mark.remove();
          const span = document.createElement('span');
          span.className = 'ttt-mark ' + want;
          span.textContent = v;
          cell.appendChild(span);
        }
        cell.classList.add('filled');
      } else {
        if (mark) mark.remove();
        cell.classList.remove('filled');
      }

      cell.classList.toggle('ttt-win', !!(line && line.indexOf(i) !== -1));
      cell.classList.toggle('ttt-locked', locked);
      cell.setAttribute('aria-label', 'Feld ' + (i + 1) + ' – ' + (want ? v : 'leer'));
    });
  }

  const versus = window.Versus.create({
    gameKey: 'tic-tac-toe',
    prefix: 'ttt',
    root: root,
    moveKey: 'cell',
    invalidMessage: 'Dieses Feld ist schon belegt.',
    isLegal: function (m, idx) {
      return String(m.board || '').charAt(idx) === '.';
    },
    resultClass: function (m, cls) {
      return cls.replace(/^is-/, ''); // .ttt-result.win / .draw / .loss
    },
    renderBoard: renderBoard,
  });

  if (!versus.board) return;
  cells = Array.prototype.slice.call(versus.board.querySelectorAll('.ttt-cell'));
  if (cells.length !== 9) return;

  versus.board.addEventListener('click', function (e) {
    const cell = e.target.closest('.ttt-cell');
    if (cell) versus.move(Number(cell.dataset.index));
  });

  versus.start();
})();
