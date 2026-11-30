/**
 * NEXUS Arcade – Vier gewinnt 1v1 (gegen Freunde)
 * ============================================================================
 * Vanilla JS (ES2020). Nutzt Platform.get/Platform.post (assets/js/platform.js).
 *
 * Ablauf:
 *   1. Lobby: Freunde herausfordern / Herausforderungen verwalten / Einladungen annehmen
 *   2. Partie: Zustand wird alle 2,5 s vom Server gepollt (multiplayer_matches.state)
 *   3. Züge werden serverseitig validiert (api/match.php), Punkte dort vergeben.
 *
 * Der KI-Modus (game.js) bleibt unangetastet – diese Datei schaltet nur den
 * Modus um und betreibt die 1v1-Ansicht.
 */
(function () {
  'use strict';

  const GAME_KEY = 'connect-four';
  const COLS = 7;
  const ROWS = 6;
  const CELLS = COLS * ROWS;
  const MATCH_POLL_MS = 2500;
  const LOBBY_POLL_MS = 4000;

  const P = window.Platform || {
    isGuest: true,
    get: async function () { return { ok: false }; },
    post: async function () { return { ok: false }; },
    toast: function () {},
    confirm: async function () { return false; },
  };

  const esc = P.escapeHtml || function (s) { return String(s); };

  const S = {
    mode: 'ai',
    matchId: null,
    match: null,
    matchTimer: null,
    lobbyTimer: null,
    awaitingMove: false,
    finishedHandled: false,
    lastIncomingCount: -1,
  };

  let els = {};
  let vsCells = [];
  let vsDrops = [];

  // ------------------------------------------------------------ Brett-Helfer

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

  // ------------------------------------------------------------ Einstieg

  function init() {
    const root = document.querySelector('.gp-connectfour');
    if (!root) return;
    const vsWrap = document.getElementById('cf-mode-vs');
    if (!vsWrap) return;

    els = {
      hud: root.querySelector('.game-topbar .hud'),
      tabAi: document.getElementById('cf-tab-ai'),
      tabVs: document.getElementById('cf-tab-vs'),
      modeAi: document.getElementById('cf-mode-ai'),
      modeVs: vsWrap,
      lobby: document.getElementById('cf-vs-lobby'),
      login: document.getElementById('cf-vs-login'),
      match: document.getElementById('cf-vs-match'),
      friends: document.getElementById('cf-vs-friends'),
      outgoing: document.getElementById('cf-vs-outgoing'),
      bar: document.getElementById('cf-vs-bar'),
      status: document.getElementById('cf-vs-status'),
      board: document.getElementById('cf-vs-board'),
      dropbar: document.getElementById('cf-vs-dropbar'),
      resign: document.getElementById('cf-vs-resign'),
      lobbyBtn: document.getElementById('cf-vs-lobby-btn'),
      result: document.getElementById('cf-vs-result'),
      resultTitle: document.getElementById('cf-vs-result-title'),
      resultPoints: document.getElementById('cf-vs-result-points'),
      rematch: document.getElementById('cf-vs-rematch'),
    };

    vsCells = Array.prototype.slice.call(els.board ? els.board.querySelectorAll('.cf-cell') : []);
    vsDrops = Array.prototype.slice.call(els.dropbar ? els.dropbar.querySelectorAll('.cf-drop') : []);
    if (!els.tabAi || !els.tabVs || !els.board || vsCells.length !== CELLS) return;

    bindEvents();

    const m = parseInt(new URLSearchParams(window.location.search).get('match'), 10);
    if (m && !P.isGuest) {
      setMode('vs');
      enterMatch(m);
    }
  }

  function bindEvents() {
    els.tabAi.addEventListener('click', function () { setMode('ai'); });
    els.tabVs.addEventListener('click', function () { setMode('vs'); });

    els.board.addEventListener('click', function (e) {
      const cell = e.target.closest('.cf-cell');
      if (cell) onColumn(Number(cell.dataset.col));
    });
    els.board.addEventListener('mouseover', function (e) {
      const cell = e.target.closest('.cf-cell');
      if (cell) highlightColumn(Number(cell.dataset.col));
    });
    els.board.addEventListener('mouseleave', function () { highlightColumn(-1); });

    els.dropbar.addEventListener('click', function (e) {
      const btn = e.target.closest('.cf-drop');
      if (btn) onColumn(Number(btn.dataset.col));
    });
    els.dropbar.addEventListener('mouseover', function (e) {
      const btn = e.target.closest('.cf-drop');
      if (btn) highlightColumn(Number(btn.dataset.col));
    });
    els.dropbar.addEventListener('mouseleave', function () { highlightColumn(-1); });

    els.resign.addEventListener('click', onResign);
    els.lobbyBtn.addEventListener('click', backToLobby);
    els.rematch.addEventListener('click', onRematch);
  }

  function highlightColumn(col) {
    vsCells.forEach(function (cell) {
      cell.classList.toggle('is-hover-col', col >= 0 && Number(cell.dataset.col) === col);
    });
    vsDrops.forEach(function (btn) {
      btn.classList.toggle('is-hover-col', col >= 0 && Number(btn.dataset.col) === col);
    });
  }

  function setMode(mode) {
    S.mode = mode;
    const vs = mode === 'vs';
    els.tabAi.classList.toggle('active', !vs);
    els.tabVs.classList.toggle('active', vs);
    els.tabAi.setAttribute('aria-selected', String(!vs));
    els.tabVs.setAttribute('aria-selected', String(vs));
    els.modeAi.hidden = vs;
    els.modeVs.hidden = !vs;
    // Die KI-Kopfzeile (Modus/Runde/Zug) gilt nur für den Computer-Modus.
    if (els.hud) els.hud.hidden = vs;

    if (vs) {
      if (P.isGuest) {
        showPanel('login');
        stopTimers();
      } else if (S.matchId && S.match) {
        showPanel('match');
        refreshMatch().catch(function () {});
        startMatchPoll();
      } else {
        S.matchId = null;
        S.match = null;
        showPanel('lobby');
        loadLobby();
        startLobbyPoll();
      }
    } else {
      stopTimers();
    }
  }

  function showPanel(which) {
    els.lobby.hidden = which !== 'lobby';
    els.login.hidden = which !== 'login';
    els.match.hidden = which !== 'match';
  }

  // ------------------------------------------------------------ Lobby

  function lobbyRow(u, extraButtons) {
    return `
      <div class="cf-vs-row">
        <a class="cf-vs-user" href="/profile.php?u=${encodeURIComponent(u.username)}">
          <span class="avatar ${esc(u.preset || 'a1')}" style="width:36px;height:36px;font-size:15px;">${esc((u.username || '?').charAt(0).toUpperCase())}</span>
          <span class="cf-vs-user-meta">
            <strong>${esc(u.username)}</strong>
            <span class="text-muted" style="font-size:.76rem;">Lv. ${u.level || 1} · ${(u.points || 0).toLocaleString('de-DE')} Pkt.</span>
          </span>
        </a>
        <div class="cf-vs-row-actions">${extraButtons}</div>
      </div>`;
  }

  async function loadLobby() {
    if (S.mode !== 'vs' || S.matchId) return;

    const [fr, inv] = await Promise.all([
      P.post('/friends.php?action=list', null),
      P.post('/invites.php?action=list', null),
    ]);

    if (!fr.ok || !inv.ok) {
      els.friends.innerHTML = '<p class="text-muted mb-0">Freundesliste konnte nicht geladen werden.</p>';
      els.outgoing.innerHTML = '';
      return;
    }

    const accepted = (inv.outgoing_accepted || [])[0];
    if (accepted && accepted.match_id) {
      enterMatch(accepted.match_id);
      return;
    }

    const incoming = inv.incoming || [];
    const friends = fr.friends || [];
    const outgoing = inv.outgoing || [];

    let html = '';
    if (incoming.length) {
      html += '<div class="cf-vs-list-head">📥 Einladungen an dich</div>';
      html += incoming.map(function (i) {
        return lobbyRow(i.from,
          `<button class="btn btn-success btn-sm" data-inv="${i.invitation_id}" data-inv-act="accept">🎮 Annehmen &amp; spielen</button>
           <button class="btn btn-ghost btn-sm" data-inv="${i.invitation_id}" data-inv-act="decline">Ablehnen</button>`);
      }).join('');
    }
    if (friends.length) {
      html += '<div class="cf-vs-list-head">👥 Deine Freunde</div>';
      html += friends.map(function (f) {
        return lobbyRow(f,
          `<button class="btn btn-primary btn-sm" data-challenge="${f.id}">🎮 Herausfordern</button>`);
      }).join('');
    } else if (!incoming.length) {
      html += '<p class="text-muted mb-0">Noch keine Freunde – <a href="friends.php">suche Spieler in der Freundesliste</a>.</p>';
    }
    els.friends.innerHTML = html;

    els.outgoing.innerHTML = outgoing.length
      ? '<div class="cf-vs-list-head">📤 Warten auf Annahme</div>' + outgoing.map(function (c) {
          return lobbyRow(c.to,
            `<span class="text-muted" style="font-size:.8rem;">🎮 ${esc(c.game_name)}</span>
             <button class="btn btn-ghost btn-sm" data-inv="${c.invitation_id}" data-inv-act="cancel">Abbrechen</button>`);
        }).join('')
      : '<p class="text-muted mb-0" style="font-size:.9rem;">Keine offenen Herausforderungen.</p>';
  }

  function bindLobbyActions(e) {
    const challengeBtn = e.target.closest('[data-challenge]');
    if (challengeBtn) {
      challengeBtn.disabled = true;
      P.post('/invites.php', { action: 'send', user_id: Number(challengeBtn.dataset.challenge), game_key: GAME_KEY })
        .then(function (res) {
          if (res.ok) P.toast(res.message || 'Herausforderung gesendet!', 'success');
          else P.toast(res.error || 'Fehler.', 'error');
        })
        .then(loadLobby)
        .catch(function () { challengeBtn.disabled = false; });
      return;
    }

    const invBtn = e.target.closest('[data-inv]');
    if (invBtn) {
      const act = invBtn.dataset.invAct;
      invBtn.disabled = true;
      P.post('/invites.php', { action: act, invitation_id: Number(invBtn.dataset.inv) })
        .then(async function (res) {
          if (!res.ok) {
            P.toast(res.error || 'Fehler.', 'error');
            await loadLobby();
            return;
          }
          if (act === 'accept' && res.url) {
            P.toast('Partie gestartet!', 'success');
            window.location.href = res.url;
            return;
          }
          P.toast(res.message || 'Erledigt!', 'success');
          await loadLobby();
        })
        .catch(function () { invBtn.disabled = false; });
    }
  }

  function startLobbyPoll() {
    stopMatchPoll();
    if (S.lobbyTimer) return;
    S.lobbyTimer = setInterval(async function () {
      if (S.mode !== 'vs' || S.matchId || P.isGuest) return;
      const res = await P.post('/invites.php?action=list', null).catch(function () { return null; });
      if (!res || !res.ok) return;
      const accepted = (res.outgoing_accepted || [])[0];
      if (accepted && accepted.match_id) {
        P.toast('Deine Herausforderung wurde angenommen!', 'success');
        enterMatch(accepted.match_id);
      } else {
        const incomingCount = (res.incoming || []).length;
        if (incomingCount !== S.lastIncomingCount) {
          S.lastIncomingCount = incomingCount;
          loadLobby();
        }
      }
    }, LOBBY_POLL_MS);
  }

  // ------------------------------------------------------------ Partie

  function enterMatch(matchId) {
    S.matchId = matchId;
    S.finishedHandled = false;
    S.awaitingMove = false;
    if (typeof P.currentMatchId !== 'undefined') P.currentMatchId = matchId;
    showPanel('match');
    stopTimers();
    refreshMatch().then(startMatchPoll).catch(function () { startMatchPoll(); });
  }

  function startMatchPoll() {
    stopTimers();
    S.matchTimer = setInterval(async function () {
      if (S.mode !== 'vs' || !S.matchId) return;
      if (S.match && S.match.status !== 'active') { stopMatchPoll(); return; }
      if (S.awaitingMove) return;
      refreshMatch().catch(function () {});
    }, MATCH_POLL_MS);
  }

  function stopMatchPoll() {
    if (S.matchTimer) { clearInterval(S.matchTimer); S.matchTimer = null; }
  }

  function stopTimers() {
    stopMatchPoll();
    if (S.lobbyTimer) { clearInterval(S.lobbyTimer); S.lobbyTimer = null; }
  }

  async function refreshMatch() {
    if (!S.matchId) return;
    const res = await P.get('/match.php?action=state&match_id=' + encodeURIComponent(S.matchId));
    if (!res || !res.ok) {
      if (res && res.error && els.status) {
        els.status.className = 'cf-status is-done';
        els.status.textContent = res.error;
      }
      return;
    }
    renderMatch(res.match);
  }

  function renderMatch(m) {
    if (!m) return;
    const previousStatus = S.match ? S.match.status : null;
    S.match = m;

    const px = m.players.X || {};
    const po = m.players.O || {};
    const mySym = m.my_symbol;
    const meRow = function (sym, p) {
      const isMe = sym === mySym;
      const active = m.status === 'active' && m.turn === sym;
      return `
        <div class="cf-vs-player ${active ? 'active' : ''} ${m.winner_user_id && p.id === m.winner_user_id ? 'winner' : ''}">
          <span class="cf-vs-sym ${sym === 'X' ? 'sx' : 'so'}">${sym}</span>
          <span class="cf-vs-player-meta">
            <strong>${esc(p.username || '?')}${isMe ? ' <span class="text-muted">(Du)</span>' : ''}</strong>
            <span class="text-muted" style="font-size:.74rem;">Lv. ${p.level || 1}</span>
          </span>
        </div>`;
    };
    els.bar.innerHTML = meRow('X', px) + '<span class="cf-vs-sep">vs</span>' + meRow('O', po);

    const board = String(m.board || '');
    const line = Array.isArray(m.win_line) ? m.win_line : winLineOf(board);
    const locked = m.status !== 'active' || !m.my_turn;

    els.board.classList.toggle('cf-locked', locked);
    els.board.classList.toggle('cf-has-winner', m.status !== 'active');

    vsCells.forEach(function (cell, i) {
      const v = board.charAt(i) || '.';
      const filled = v !== '.';
      cell.classList.remove('is-hover-col');
      cell.classList.toggle('filled', filled);
      cell.classList.toggle('cf-win', !!(line && line.indexOf(i) !== -1));
      cell.classList.toggle('cf-last', m.last === i);

      const existing = cell.querySelector('.cf-stone');
      if (!filled) {
        if (existing) existing.remove();
        cell.setAttribute('aria-label', 'Spalte ' + ((i % COLS) + 1) + ', Reihe ' + (Math.floor(i / COLS) + 1) + ' – leer');
        return;
      }
      if (!existing) {
        const stone = document.createElement('span');
        stone.className = 'cf-stone ' + (v === 'X' ? 'cf-x' : 'cf-o');
        cell.appendChild(stone);
      }
      cell.setAttribute('aria-label', 'Spalte ' + ((i % COLS) + 1) + ', Reihe ' + (Math.floor(i / COLS) + 1) + ' – ' + v);
    });

    vsDrops.forEach(function (btn) { btn.disabled = locked; });

    const opponent = mySym === 'X' ? po : px;
    if (m.status === 'active') {
      if (m.my_turn) {
        els.status.className = 'cf-status is-player';
        els.status.innerHTML = 'Du bist am Zug <span class="cf-sym">(' + mySym + ')</span>';
      } else {
        els.status.className = 'cf-status is-ai';
        els.status.innerHTML = esc(opponent.username || 'Gegner') + ' ist am Zug<span class="cf-dots" aria-hidden="true"><i></i><i></i><i></i></span>';
      }
    } else {
      els.status.className = 'cf-status is-done';
      els.status.textContent = 'Partie beendet';
    }

    if (m.status !== 'active' && !S.finishedHandled) {
      S.finishedHandled = true;
      showVsResult(m);
    }
    if (m.status === 'active' && previousStatus !== 'active') {
      els.result.hidden = true;
    }
  }

  function showVsResult(m) {
    const winnerId = m.winner_user_id;
    let title;
    if (m.status === 'aborted') {
      title = 'Partie abgelaufen ⌛';
    } else if (!winnerId) {
      title = 'Unentschieden 🤝';
    } else if (winnerId === P.user.id) {
      title = 'Sieg! 🎉';
    } else {
      title = 'Niederlage 😔';
    }

    els.resultTitle.className = 'cf-result-title ' +
      (m.status === 'aborted' ? 'is-loss' : !winnerId ? 'is-draw' : winnerId === P.user.id ? 'is-win' : 'is-loss');
    els.resultTitle.textContent = title;

    const myAward = (m.awards || {})[String(P.user.id)] || (m.awards || {})[P.user.id];
    if (myAward && (myAward.points || myAward.xp)) {
      els.resultPoints.textContent = '+' + myAward.points + ' Punkte · +' + myAward.xp + ' XP';
      els.resultPoints.classList.add('has-points');
      P.toast('1v1: +' + myAward.points + ' Punkte', 'success');
    } else {
      els.resultPoints.textContent = '';
      els.resultPoints.classList.remove('has-points');
    }
    els.result.hidden = false;
  }

  function onColumn(col) {
    if (!S.match || S.match.status !== 'active' || !S.match.my_turn || S.awaitingMove) return;
    const board = String(S.match.board || '');
    if (colFull(board, col)) {
      P.toast('Diese Spalte ist voll.', 'error');
      return;
    }

    S.awaitingMove = true;
    P.post('/match.php', { action: 'move', match_id: S.matchId, column: col })
      .then(function (res) {
        if (res && res.ok && res.match) {
          renderMatch(res.match);
        } else if (res && res.error) {
          P.toast(res.error, 'error');
          refreshMatch().catch(function () {});
        }
      })
      .catch(function () { P.toast('Netzwerkfehler – Zug wurde evtl. nicht übertragen.', 'error'); })
      .then(function () { S.awaitingMove = false; });
  }

  async function onResign() {
    if (!S.match || S.match.status !== 'active') return;
    const okGo = await P.confirm('Willst du wirklich aufgeben? Dein Gegner gewinnt damit.', { ok: 'Aufgeben', cancel: 'Weiterspielen' });
    if (!okGo) return;
    const res = await P.post('/match.php', { action: 'resign', match_id: S.matchId });
    if (res && res.ok && res.match) renderMatch(res.match);
    else if (res && res.error) P.toast(res.error, 'error');
  }

  function backToLobby() {
    stopTimers();
    S.matchId = null;
    S.match = null;
    if (typeof P.currentMatchId !== 'undefined') P.currentMatchId = null;
    if (P.isGuest) { showPanel('login'); return; }
    showPanel('lobby');
    loadLobby();
    startLobbyPoll();
  }

  async function onRematch() {
    if (!S.match) return;
    const opponentId = S.match.opponent_id;
    if (!opponentId) return;
    els.rematch.disabled = true;
    const res = await P.post('/invites.php', { action: 'send', user_id: opponentId, game_key: GAME_KEY });
    els.rematch.disabled = false;
    if (res.ok) {
      P.toast(res.message || 'Revanche angefragt!', 'success');
      backToLobby();
    } else if (res.error) {
      P.toast(res.error, 'error');
    }
  }

  // ------------------------------------------------------------ Start

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }

  document.addEventListener('click', function (e) {
    if (S.mode !== 'vs' || !els.friends) return;
    bindLobbyActions(e);
  });
})();
