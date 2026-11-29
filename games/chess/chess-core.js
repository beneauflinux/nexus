/**
 * NEXUS Arcade – Schach-Regel-Engine (Vanilla JS, keine Abhängigkeiten)
 * ============================================================================
 * Vollständige Schachregeln: Rochade, en passant, Umwandlung, Schach/Matt,
 * Patt, 50-Züge-Regel, dreifache Stellungswiederholung, unzureichendes
 * Material, SAN-Notation, FEN-Import/-Export, Undo.
 *
 * Brettdarstellung: Array mit 64 Feldern, Index 0 = a8 … 63 = h1
 * (Reihe 0 ist die 8. Reihe). Figuren: PNBRQK (weiß), pnbrqk (schwarz).
 */
(function (global) {
  'use strict';

  const START_FEN = 'rnbqkbnr/pppppppp/8/8/8/8/PPPPPPPP/RNBQKBNR w KQkq - 0 1';
  const FILES = 'abcdefgh';

  const KNIGHT_DELTAS = [[-2, -1], [-2, 1], [-1, -2], [-1, 2], [1, -2], [1, 2], [2, -1], [2, 1]];
  const KING_DELTAS = [[-1, -1], [-1, 0], [-1, 1], [0, -1], [0, 1], [1, -1], [1, 0], [1, 1]];
  const BISHOP_DIRS = [[-1, -1], [-1, 1], [1, -1], [1, 1]];
  const ROOK_DIRS = [[-1, 0], [1, 0], [0, -1], [0, 1]];

  function colorOf(p) {
    if (!p || p === '.') return null;
    return p === p.toUpperCase() ? 'w' : 'b';
  }
  function typeOf(p) { return p ? p.toUpperCase() : null; }
  function other(color) { return color === 'w' ? 'b' : 'w'; }
  function inBoard(r, c) { return r >= 0 && r < 8 && c >= 0 && c < 8; }
  function idx(r, c) { return r * 8 + c; }
  function rowOf(i) { return i >> 3; }
  function colOf(i) { return i & 7; }
  function squareName(i) { return FILES[colOf(i)] + (8 - rowOf(i)); }
  function squareIndex(name) {
    if (!name || name.length < 2) return -1;
    const c = FILES.indexOf(name[0]);
    const r = 8 - parseInt(name[1], 10);
    return inBoard(r, c) ? idx(r, c) : -1;
  }

  /** FEN → Position (ohne Historie) */
  function parseFen(fen) {
    const parts = String(fen || START_FEN).trim().split(/\s+/);
    const board = new Array(64).fill('.');
    let r = 0, c = 0;
    for (const ch of parts[0]) {
      if (ch === '/') { r++; c = 0; continue; }
      if (/\d/.test(ch)) { c += parseInt(ch, 10); continue; }
      if (r < 8 && c < 8) board[idx(r, c)] = ch;
      c++;
    }
    return {
      board,
      turn: parts[1] === 'b' ? 'b' : 'w',
      castling: parts[2] && parts[2] !== '-' ? parts[2] : '',
      ep: parts[3] && parts[3] !== '-' ? parts[3] : '',
      half: parseInt(parts[4] || '0', 10) || 0,
      full: parseInt(parts[5] || '1', 10) || 1,
    };
  }

  function toFen(pos) {
    let out = '';
    for (let r = 0; r < 8; r++) {
      let empty = 0;
      for (let c = 0; c < 8; c++) {
        const p = pos.board[idx(r, c)];
        if (p === '.') { empty++; continue; }
        if (empty) { out += empty; empty = 0; }
        out += p;
      }
      if (empty) out += empty;
      if (r < 7) out += '/';
    }
    return [
      out,
      pos.turn,
      pos.castling || '-',
      pos.ep || '-',
      pos.half || 0,
      pos.full || 1,
    ].join(' ');
  }

  function clonePos(pos) {
    return {
      board: pos.board.slice(),
      turn: pos.turn,
      castling: pos.castling,
      ep: pos.ep,
      half: pos.half,
      full: pos.full,
    };
  }

  /** Stellungsschlüssel für Wiederholungsprüfung (Figur + Zugrecht + Rochade + ep) */
  function positionKey(pos) {
    return toFen(pos).split(' ').slice(0, 4).join(' ');
  }

  function findKing(pos, color) {
    const k = color === 'w' ? 'K' : 'k';
    for (let i = 0; i < 64; i++) if (pos.board[i] === k) return i;
    return -1;
  }

  /** Greift die Figur auf $from das Feld $to an? (ohne Königssicherheit) */
  function attacksSquare(pos, from, to, piece) {
    const p = piece || pos.board[from];
    if (!p || p === '.') return false;
    const dr = rowOf(to) - rowOf(from);
    const dc = colOf(to) - colOf(from);
    const adr = Math.abs(dr), adc = Math.abs(dc);
    const color = colorOf(p);
    switch (typeOf(p)) {
      case 'P':
        return adc === 1 && dr === (color === 'w' ? -1 : 1);
      case 'N':
        return (adr === 2 && adc === 1) || (adr === 1 && adc === 2);
      case 'K':
        return adr <= 1 && adc <= 1 && (adr + adc) > 0;
      case 'B':
        return adr === adc && adr > 0 && pathClear(pos, from, to);
      case 'R':
        return ((adr === 0 && adc > 0) || (adc === 0 && adr > 0)) && pathClear(pos, from, to);
      case 'Q':
        return ((adr === adc && adr > 0) || ((adr === 0) !== (adc === 0)) && (adr + adc) > 0) && pathClear(pos, from, to);
    }
    return false;
  }

  function pathClear(pos, from, to) {
    const dr = Math.sign(rowOf(to) - rowOf(from));
    const dc = Math.sign(colOf(to) - colOf(from));
    let r = rowOf(from) + dr, c = colOf(from) + dc;
    const tr = rowOf(to), tc = colOf(to);
    while (r !== tr || c !== tc) {
      if (pos.board[idx(r, c)] !== '.') return false;
      r += dr; c += dc;
    }
    return true;
  }

  /** Wird $square von einer Figur der Farbe $byColor angegriffen? */
  function isAttacked(pos, square, byColor) {
    for (let i = 0; i < 64; i++) {
      const p = pos.board[i];
      if (p === '.' || colorOf(p) !== byColor) continue;
      if (attacksSquare(pos, i, square, p)) return true;
    }
    return false;
  }

  function inCheck(pos, color) {
    const k = findKing(pos, color);
    if (k < 0) return false;
    return isAttacked(pos, k, other(color));
  }

  /** Pseudo-legale Züge (ohne Königssicherheit) */
  function generatePseudo(pos) {
    const moves = [];
    const me = pos.turn;
    const them = other(me);
    const epIdx = pos.ep ? squareIndex(pos.ep) : -1;

    for (let from = 0; from < 64; from++) {
      const p = pos.board[from];
      if (p === '.' || colorOf(p) !== me) continue;
      const r = rowOf(from), c = colOf(from);
      const type = typeOf(p);

      const push = (to, promo, flags) => {
        moves.push({
          from, to, promo: promo || null,
          capture: !!(flags && flags.capture),
          ep: !!(flags && flags.ep),
          castle: flags && flags.castle ? flags.castle : null,
          promotion: !!promo,
          double: !!(flags && flags.double),
        });
      };

      if (type === 'P') {
        const dir = me === 'w' ? -1 : 1;
        const startRow = me === 'w' ? 6 : 1;
        const promoRow = me === 'w' ? 0 : 7;
        const one = idx(r + dir, c);

        if (inBoard(r + dir, c) && pos.board[one] === '.') {
          if (r + dir === promoRow) {
            for (const q of ['Q', 'R', 'B', 'N']) push(one, q);
          } else {
            push(one);
            const two = idx(r + 2 * dir, c);
            if (r === startRow && pos.board[two] === '.') push(two, null, { double: true });
          }
        }

        for (const dc of [-1, 1]) {
          if (!inBoard(r + dir, c + dc)) continue;
          const to = idx(r + dir, c + dc);
          const target = pos.board[to];
          if (target !== '.' && colorOf(target) === them) {
            if (r + dir === promoRow) {
              for (const q of ['Q', 'R', 'B', 'N']) push(to, q, { capture: true });
            } else {
              push(to, null, { capture: true });
            }
          } else if (target === '.' && to === epIdx) {
            push(to, null, { capture: true, ep: true });
          }
        }
        continue;
      }

      if (type === 'N' || type === 'K') {
        const deltas = type === 'N' ? KNIGHT_DELTAS : KING_DELTAS;
        for (const [dr, dc] of deltas) {
          const nr = r + dr, nc = c + dc;
          if (!inBoard(nr, nc)) continue;
          const to = idx(nr, nc);
          const target = pos.board[to];
          if (target === '.' || colorOf(target) === them) push(to, null, { capture: target !== '.' });
        }

        if (type === 'K') {
          // Rochade: Rechte + leere Felder (Angriffe prüft die Legalitätsfilterung)
          const kingIdx = me === 'w' ? 60 : 4; // e1 / e8
          if (from === kingIdx && !isAttacked(pos, kingIdx, them)) {
            const rights = pos.castling || '';
            const kSide = me === 'w' ? 'K' : 'k';
            const qSide = me === 'w' ? 'Q' : 'q';
            const rank = me === 'w' ? 7 : 0;
            if (rights.indexOf(kSide) !== -1 &&
                pos.board[idx(rank, 5)] === '.' && pos.board[idx(rank, 6)] === '.' &&
                pos.board[idx(rank, 7)] === (me === 'w' ? 'R' : 'r') &&
                !isAttacked(pos, idx(rank, 5), them) && !isAttacked(pos, idx(rank, 6), them)) {
              push(idx(rank, 6), null, { castle: 'k' });
            }
            if (rights.indexOf(qSide) !== -1 &&
                pos.board[idx(rank, 1)] === '.' && pos.board[idx(rank, 2)] === '.' && pos.board[idx(rank, 3)] === '.' &&
                pos.board[idx(rank, 0)] === (me === 'w' ? 'R' : 'r') &&
                !isAttacked(pos, idx(rank, 3), them) && !isAttacked(pos, idx(rank, 2), them)) {
              push(idx(rank, 2), null, { castle: 'q' });
            }
          }
        }
        continue;
      }

      const dirs = type === 'B' ? BISHOP_DIRS : type === 'R' ? ROOK_DIRS : BISHOP_DIRS.concat(ROOK_DIRS);
      for (const [dr, dc] of dirs) {
        let nr = r + dr, nc = c + dc;
        while (inBoard(nr, nc)) {
          const to = idx(nr, nc);
          const target = pos.board[to];
          if (target === '.') {
            push(to);
          } else {
            if (colorOf(target) === them) push(to, null, { capture: true });
            break;
          }
          nr += dr; nc += dc;
        }
      }
    }
    return moves;
  }

  /** Zug anwenden – gibt neue Position zurück (unverändert bei illegalem Zug) */
  function applyMove(pos, move) {
    const p = clonePos(pos);
    const from = move.from, to = move.to;
    const piece = p.board[from];
    if (!piece || piece === '.') return p;
    const color = colorOf(piece);
    const type = typeOf(piece);
    const captured = p.board[to];
    const isCapture = (captured !== '.' && captured !== undefined) || move.ep;

    // en passant: geschlagenen Bauern entfernen
    if (move.ep) {
      const capRow = rowOf(to) + (color === 'w' ? 1 : -1);
      p.board[idx(capRow, colOf(to))] = '.';
    }

    p.board[to] = piece;
    p.board[from] = '.';

    // Umwandlung
    if (type === 'P' && (rowOf(to) === 0 || rowOf(to) === 7)) {
      const q = (move.promo || 'Q').toUpperCase();
      p.board[to] = color === 'w' ? q : q.toLowerCase();
    }

    // Rochade: Turm mitziehen
    if (move.castle) {
      const rank = color === 'w' ? 7 : 0;
      if (move.castle === 'k') {
        p.board[idx(rank, 5)] = p.board[idx(rank, 7)];
        p.board[idx(rank, 7)] = '.';
      } else {
        p.board[idx(rank, 3)] = p.board[idx(rank, 0)];
        p.board[idx(rank, 0)] = '.';
      }
    }

    // Rochaderechte aktualisieren
    let rights = p.castling || '';
    if (type === 'K') {
      rights = rights.replace(color === 'w' ? /[KQ]/g : /[kq]/g, '');
    }
    if (from === 63 || to === 63) rights = rights.replace('K', '');
    if (from === 56 || to === 56) rights = rights.replace('Q', '');
    if (from === 7 || to === 7) rights = rights.replace('k', '');
    if (from === 0 || to === 0) rights = rights.replace('q', '');
    p.castling = rights;

    // en-passant-Feld setzen
    p.ep = '';
    if (type === 'P' && Math.abs(rowOf(to) - rowOf(from)) === 2) {
      p.ep = squareName(idx((rowOf(to) + rowOf(from)) / 2, colOf(to)));
    }

    // 50-Züge-Regel
    p.half = (type === 'P' || isCapture) ? 0 : (p.half + 1);

    if (color === 'b') p.full = (p.full || 1) + 1;
    p.turn = other(color);
    return p;
  }

  /** Legalitätsprüfung: eigener König darf nach dem Zug nicht im Schach stehen */
  function isLegal(pos, move) {
    const color = pos.turn;
    const next = applyMove(pos, move);
    const k = findKing(next, color);
    if (k < 0) return false;
    return !isAttacked(next, k, other(color));
  }

  function generateMoves(pos) {
    const pseudo = generatePseudo(pos);
    const legal = [];
    for (const m of pseudo) if (isLegal(pos, m)) legal.push(m);
    return legal;
  }

  function findMove(pos, from, to, promo) {
    const list = generateMoves(pos);
    const p = (promo || '').toUpperCase();
    for (const m of list) {
      if (m.from !== from || m.to !== to) continue;
      if (m.promotion && p && m.promo !== p) continue;
      if (!m.promotion && p) continue;
      return m;
    }
    return null;
  }

  /** SAN-Notation eines legalen Zugs (vor der Ausführung) */
  function moveToSan(pos, move) {
    if (move.castle) {
      var base = move.castle === 'k' ? 'O-O' : 'O-O-O';
    } else {
      const piece = pos.board[move.from];
      const type = typeOf(piece);
      const target = squareName(move.to);
      let san = '';

      if (type === 'P') {
        if (move.capture) san += FILES[colOf(move.from)] + 'x';
        san += target;
        if (move.promotion) san += '=' + move.promo.toUpperCase();
      } else {
        san += type;
        // Eindeutigkeit: welche anderen Figuren desselben Typs erreichen das Feld?
        const rivals = generateMoves(pos).filter(function (m) {
          return m.to === move.to && m.from !== move.from &&
            typeOf(pos.board[m.from]) === type && colorOf(pos.board[m.from]) === colorOf(piece);
        });
        if (rivals.length) {
          const sameFile = rivals.some(function (m) { return colOf(m.from) === colOf(move.from); });
          const sameRank = rivals.some(function (m) { return rowOf(m.from) === rowOf(move.from); });
          if (!sameFile) san += FILES[colOf(move.from)];
          else if (!sameRank) san += String(8 - rowOf(move.from));
          else san += squareName(move.from);
        }
        if (move.capture) san += 'x';
        san += target;
      }
      base = san;
    }

    const next = applyMove(pos, move);
    if (inCheck(next, next.turn)) {
      base += generateMoves(next).length === 0 ? '#' : '+';
    }
    return base;
  }

  /** Unzureichendes Material (nur K, K+B, K+N, K+B vs K+B gleicher Feldfarbe) */
  function insufficientMaterial(pos) {
    const pieces = [];
    for (let i = 0; i < 64; i++) {
      const p = pos.board[i];
      if (p === '.' || typeOf(p) === 'K') continue;
      pieces.push({ type: typeOf(p), color: colorOf(p), dark: ((rowOf(i) + colOf(i)) % 2) === 1 });
      if (pieces.length > 2) return false;
    }
    if (pieces.length === 0) return true;
    if (pieces.length === 1) return pieces[0].type === 'B' || pieces[0].type === 'N';
    if (pieces.length === 2) {
      return pieces[0].type === 'B' && pieces[1].type === 'B' && pieces[0].dark === pieces[1].dark;
    }
    return false;
  }

  /**
   * Spielstatus bestimmen.
   * @param {object} pos
   * @param {string[]} keys Stellungsschlüssel (inkl. aktueller Stellung) für 3×-Wiederholung
   * @returns {{over:boolean,result:string|null,reason:string,winner:string|null}}
   */
  function status(pos, keys) {
    const moves = generateMoves(pos);
    const check = inCheck(pos, pos.turn);
    if (moves.length === 0) {
      if (check) return { over: true, result: pos.turn === 'w' ? '0-1' : '1-0', reason: 'checkmate', winner: other(pos.turn) };
      return { over: true, result: '1/2-1/2', reason: 'stalemate', winner: null };
    }
    if (pos.half >= 100) return { over: true, result: '1/2-1/2', reason: 'fifty', winner: null };
    if (insufficientMaterial(pos)) return { over: true, result: '1/2-1/2', reason: 'material', winner: null };
    if (keys && keys.length) {
      const key = positionKey(pos);
      let n = 0;
      for (const k of keys) if (k === key) n++;
      if (n >= 3) return { over: true, result: '1/2-1/2', reason: 'repetition', winner: null };
    }
    return { over: false, result: null, reason: check ? 'check' : '', winner: null };
  }

  const REASON_TEXT = {
    checkmate: 'Schachmatt',
    stalemate: 'Patt – Remis',
    fifty: 'Remis: 50-Züge-Regel',
    repetition: 'Remis: dreifache Stellungswiederholung',
    material: 'Remis: unzureichendes Material',
    resign: 'Aufgabe',
    draw: 'Remis vereinbart',
    timeout: 'Zeit abgelaufen',
    aborted: 'Partie abgebrochen',
  };

  /**
   * Hochlevel-Spielobjekt für die UI.
   */
  function ChessGame(fen) {
    this.reset(fen);
  }

  ChessGame.prototype.reset = function (fen) {
    this.startFen = fen || START_FEN;
    this.pos = parseFen(this.startFen);
    this.moves = [];        // { from, to, promo, san, capture, ... }
    this.fens = [toFen(this.pos)];
    this.keys = [positionKey(this.pos)];
    this.captured = { w: [], b: [] }; // geschlagene Figuren je Farbe (w = weiße Figuren wurden geschlagen)
  };

  ChessGame.prototype.fen = function () { return toFen(this.pos); };
  ChessGame.prototype.turn = function () { return this.pos.turn; };
  ChessGame.prototype.legalMoves = function () { return generateMoves(this.pos); };
  ChessGame.prototype.inCheck = function () { return inCheck(this.pos, this.pos.turn); };
  ChessGame.prototype.status = function () { return status(this.pos, this.keys); };
  ChessGame.prototype.lastMove = function () { return this.moves.length ? this.moves[this.moves.length - 1] : null; };

  ChessGame.prototype.movesFrom = function (from) {
    return this.legalMoves().filter(function (m) { return m.from === from; });
  };

  /** Zug ausführen; gibt den Zug (inkl. SAN) zurück oder null. */
  ChessGame.prototype.move = function (from, to, promo) {
    const fromIdx = typeof from === 'number' ? from : squareIndex(from);
    const toIdx = typeof to === 'number' ? to : squareIndex(to);
    if (fromIdx < 0 || toIdx < 0) return null;
    const m = findMove(this.pos, fromIdx, toIdx, promo);
    if (!m) return null;
    const san = moveToSan(this.pos, m);
    const capturedPiece = m.ep
      ? this.pos.board[idx(rowOf(toIdx) + (this.pos.turn === 'w' ? 1 : -1), colOf(toIdx))]
      : this.pos.board[toIdx];
    this.pos = applyMove(this.pos, m);
    m.san = san;
    this.moves.push(m);
    this.fens.push(this.fen());
    this.keys.push(positionKey(this.pos));
    if (capturedPiece && capturedPiece !== '.') {
      this.captured[colorOf(capturedPiece)].push(capturedPiece);
    }
    return m;
  };

  /** Letzte Halbzüge zurücknehmen und Stellung sauber neu aufbauen. */
  ChessGame.prototype.undo = function (plies) {
    const n = Math.max(1, plies || 1);
    if (!this.moves.length) return false;
    const keep = Math.max(0, this.moves.length - n);
    const replay = this.moves.slice(0, keep).map(function (m) {
      return { from: m.from, to: m.to, promo: m.promo };
    });
    this.reset(this.startFen);
    for (const m of replay) this.move(m.from, m.to, m.promo);
    return true;
  };

  /**
   * Stellung aus FEN übernehmen (für 1v1: Server liefert die FEN).
   * Die Zugliste wird separat im UI geführt.
   */
  ChessGame.prototype.setFen = function (fen) {
    this.startFen = fen || START_FEN;
    this.pos = parseFen(fen);
    this.moves = [];
    this.fens = [toFen(this.pos)];
    this.keys = [positionKey(this.pos)];
    this.captured = { w: [], b: [] };
  };

  /** Materialwert (Bauer=1 … Dame=9) je Farbe – für Fallback-Bot & Bewertung */
  function material(pos) {
    const val = { P: 1, N: 3, B: 3, R: 5, Q: 9, K: 0 };
    let w = 0, b = 0;
    for (let i = 0; i < 64; i++) {
      const p = pos.board[i];
      if (p === '.') continue;
      const v = val[typeOf(p)] || 0;
      if (colorOf(p) === 'w') w += v; else b += v;
    }
    return { w, b };
  }

  /** Einfacher Fallback-Bot (kein WASM): Material + Zufall, passt sich grob der Elo an. */
  function fallbackBestMove(pos, elo) {
    const moves = generateMoves(pos);
    if (!moves.length) return null;
    const target = Math.max(500, Math.min(2800, elo || 1200));
    const blunder = Math.max(0, Math.min(0.85, (1500 - target) / 1500 * 0.9));
    if (Math.random() < blunder) return moves[Math.floor(Math.random() * moves.length)];

    let best = null, bestScore = -Infinity;
    for (const m of moves) {
      const next = applyMove(pos, m);
      const mat = material(next);
      let score = (next.turn === 'w' ? mat.w - mat.b : mat.b - mat.w);
      // Kleine Zufallskomponente, damit schwache Stufen variieren
      score += (Math.random() * (2800 - target)) / 1400;
      if (inCheck(next, next.turn)) score += 0.6;
      if (score > bestScore) { bestScore = score; best = m; }
    }
    return best;
  }

  global.ChessCore = {
    START_FEN: START_FEN,
    FILES: FILES,
    parseFen: parseFen,
    toFen: toFen,
    clonePos: clonePos,
    positionKey: positionKey,
    squareName: squareName,
    squareIndex: squareIndex,
    rowOf: rowOf,
    colOf: colOf,
    idx: idx,
    colorOf: colorOf,
    typeOf: typeOf,
    other: other,
    inCheck: inCheck,
    isAttacked: isAttacked,
    generateMoves: generateMoves,
    applyMove: applyMove,
    moveToSan: moveToSan,
    insufficientMaterial: insufficientMaterial,
    status: status,
    material: material,
    fallbackBestMove: fallbackBestMove,
    REASON_TEXT: REASON_TEXT,
    Game: ChessGame,
  };
})(typeof window !== 'undefined' ? window : globalThis);
