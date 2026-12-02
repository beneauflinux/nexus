/**
 * NEXUS Arcade – Reversi 1v1 (gegen Freunde)
 * ============================================================================
 * Lobby, Polling, Aufgabe und Ergebnis kommen aus assets/js/versus.js; diese
 * Datei liefert nur das Reversi-Brett (Steine, Zug-Hinweise, Steinestand).
 *
 * Der KI-Modus (game.js) bleibt unangetastet – hier wird nur der Modus
 * umgeschaltet und das 1v1-Brett gezeichnet.
 */
(function () {
  'use strict';

  const SIZE = 8;
  const CELLS = SIZE * SIZE;

  const root = document.querySelector('.gp-reversi');
  const scorebar = document.getElementById('rv-vs-scorebar');
  if (!root || !window.Versus || !scorebar || !document.getElementById('rv-mode-vs')) return;

  let cells = [];

  function rowOf(i) { return Math.floor(i / SIZE); }
  function colOf(i) { return i % SIZE; }

  function counts(board) {
    let x = 0;
    let o = 0;
    for (let i = 0; i < CELLS; i++) {
      if (board.charAt(i) === 'X') x++;
      else if (board.charAt(i) === 'O') o++;
    }
    return { X: x, O: o };
  }

  function labelFor(idx, sym, legal) {
    const base = 'Reihe ' + (rowOf(idx) + 1) + ', Spalte ' + (colOf(idx) + 1);
    if (legal.indexOf(idx) !== -1) return base + ' – Zug möglich';
    if (!sym || sym === '.') return base + ' – leer';
    return base + ' – ' + (sym === 'X' ? 'schwarz' : 'weiß');
  }

  function renderBoard(m) {
    const board = String(m.board || '');
    const legal = Array.isArray(m.legal) ? m.legal : [];
    const flips = Array.isArray(m.flips) ? m.flips : [];

    cells.forEach(function (cell, i) {
      cell.classList.remove('rv-last', 'rv-legal', 'rv-turned');
      const sym = board.charAt(i);
      const existing = cell.querySelector('.rv-stone');

      if (!sym || sym === '.') {
        if (existing) existing.remove();
        cell.classList.remove('filled');
      } else {
        if (!existing || !existing.classList.contains(sym === 'X' ? 'rv-x' : 'rv-o')) {
          if (existing) existing.remove();
          const stone = document.createElement('span');
          stone.className = 'rv-stone ' + (sym === 'X' ? 'rv-x' : 'rv-o');
          cell.appendChild(stone);
        }
        cell.classList.add('filled');
      }

      if (m.last === i) cell.classList.add('rv-last');
      if (legal.indexOf(i) !== -1) cell.classList.add('rv-legal');
      if (flips.indexOf(i) !== -1) {
        void cell.offsetWidth; // Animation neu starten
        cell.classList.add('rv-flipped');
        // Der gesetzte Stein ist schon über rv-last markiert; nur die gedrehten hervorheben.
        if (i !== m.last) cell.classList.add('rv-turned');
      }
      cell.setAttribute('aria-label', labelFor(i, sym, legal));
    });

    const mySym = m.my_symbol;
    const c = counts(board);
    scorebar.innerHTML =
      '<span class="rv-score"><span class="rv-score-stone rv-stone-black" aria-hidden="true"></span>'
      + 'Du <span class="rv-score-sym">' + mySym + '</span> <b>' + (c[mySym] || 0) + '</b></span>'
      + '<span class="rv-score-sep" aria-hidden="true">·</span>'
      + '<span class="rv-score"><span class="rv-score-stone rv-stone-white" aria-hidden="true"></span>'
      + 'Gegner <span class="rv-score-sym">' + (mySym === 'X' ? 'O' : 'X') + '</span> <b>'
      + (c[mySym === 'X' ? 'O' : 'X'] || 0) + '</b></span>';
  }

  const versus = window.Versus.create({
    gameKey: 'reversi',
    prefix: 'rv',
    root: root,
    moveKey: 'cell',
    invalidMessage: 'Dieses Feld ist nicht spielbar.',
    isLegal: function (m, idx) {
      return (Array.isArray(m.legal) ? m.legal : []).indexOf(idx) !== -1;
    },
    statusNote: function (m, mySym) {
      return m.pass && m.pass !== mySym ? ' – dein Gegner musste aussetzen' : '';
    },
    renderBoard: renderBoard,
  });

  if (!versus.board) return;
  cells = Array.prototype.slice.call(versus.board.querySelectorAll('.rv-cell'));
  if (cells.length !== CELLS) return;

  versus.board.addEventListener('click', function (e) {
    const cell = e.target.closest('.rv-cell');
    if (cell) versus.move(Number(cell.dataset.index));
  });

  versus.start();
})();
