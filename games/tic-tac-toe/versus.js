/**
 * NEXUS Arcade – Tic-Tac-Toe 1v1 (gegen Freunde)
 * ============================================================================
 * Vanilla JS (ES2020). Nutzt Platform.get/Platform.post (assets/js/platform.js).
 *
 * Ablauf:
 *   1. Lobby: Freunde herausfordern / Herausforderungen verwalten / Einladungen annehmen
 *   2. Partie: Zustand wird alle 2,5 s vom Server gepollt (multiplayer_matches.state)
 *   3. Züge werden serverseitig validiert (api/match.php), Punkte dort vergeben.
 *
 * Der KI-Modus (game.js) bleibt unangetastet – dieser Datei schaltet nur den
 * Modus um und betreibt die 1v1-Ansicht.
 */
(function () {
  'use strict';

  const GAME_KEY = 'tic-tac-toe';
  const MATCH_POLL_MS = 2500;   // Partie-Zustand pollen
  const LOBBY_POLL_MS = 4000;   // Lobby auf Annahme/Einladungen prüfen

  const P = window.Platform || {
    isGuest: true,
    get: async function () { return { ok: false }; },
    post: async function () { return { ok: false }; },
    toast: function () {},
    confirm: async function () { return false; },
  };

  const esc = P.escapeHtml || function (s) { return String(s); };

  const LINES = [
    [0, 1, 2], [3, 4, 5], [6, 7, 8],
    [0, 3, 6], [1, 4, 7], [2, 5, 8],
    [0, 4, 8], [2, 4, 6],
  ];

  const S = {
    mode: 'ai',            // 'ai' | 'vs'
    matchId: null,
    match: null,
    matchTimer: null,
    lobbyTimer: null,
    awaitingMove: false,
    finishedHandled: false,
    lastIncomingCount: -1, // letzter bekannter Stand eingehender Einladungen (Lobby-Poll)
  };

  let els = {};
  let vsCells = [];

  // ------------------------------------------------------------ Einstieg

  function init() {
    const root = document.querySelector('.gp-tictactoe');
    if (!root) return;
    const vsWrap = document.getElementById('ttt-mode-vs');
    if (!vsWrap) return; // altes Markup ohne 1v1-Bereich → nichts tun

    els = {
      tabAi: document.getElementById('ttt-tab-ai'),
      tabVs: document.getElementById('ttt-tab-vs'),
      modeAi: document.getElementById('ttt-mode-ai'),
      modeVs: vsWrap,
      lobby: document.getElementById('ttt-vs-lobby'),
      login: document.getElementById('ttt-vs-login'),
      match: document.getElementById('ttt-vs-match'),
      friends: document.getElementById('ttt-vs-friends'),
      outgoing: document.getElementById('ttt-vs-outgoing'),
      bar: document.getElementById('ttt-vs-bar'),
      status: document.getElementById('ttt-vs-status'),
      board: document.getElementById('ttt-vs-board'),
      resign: document.getElementById('ttt-vs-resign'),
      lobbyBtn: document.getElementById('ttt-vs-lobby-btn'),
      result: document.getElementById('ttt-vs-result'),
      resultTitle: document.getElementById('ttt-vs-result-title'),
      resultPoints: document.getElementById('ttt-vs-result-points'),
      rematch: document.getElementById('ttt-vs-rematch'),
    };
    vsCells = Array.prototype.slice.call(els.board ? els.board.querySelectorAll('.ttt-cell') : []);
    if (!els.tabAi || !els.tabVs || !els.board || vsCells.length !== 9) return;

    bindEvents();

    // Direktlink auf eine Partie (?match=ID)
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
      const cell = e.target.closest('.ttt-cell');
      if (!cell) return;
      onCellClick(Number(cell.dataset.index));
    });

    els.resign.addEventListener('click', onResign);
    els.lobbyBtn.addEventListener('click', backToLobby);
    els.rematch.addEventListener('click', onRematch);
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

    if (vs) {
      if (P.isGuest) {
        showPanel('login');
        stopTimers();
      } else if (S.matchId && S.match) {
        // Zurück in die laufende Partie (z. B. zwischendurch im KI-Modus gespielt)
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

  /** Zeigt Lobby / Login / Match innerhalb des 1v1-Bereichs. */
  function showPanel(which) {
    els.lobby.hidden = which !== 'lobby';
    els.login.hidden = which !== 'login';
    els.match.hidden = which !== 'match';
  }

  // ------------------------------------------------------------ Lobby

  function lobbyRow(u, extraButtons) {
    return `
      <div class="ttt-vs-row">
        <a class="ttt-vs-user" href="/profile.php?u=${encodeURIComponent(u.username)}">
          <span class="avatar ${esc(u.preset || 'a1')}" style="width:36px;height:36px;font-size:15px;">${esc((u.username || '?').charAt(0).toUpperCase())}</span>
          <span class="ttt-vs-user-meta">
            <strong>${esc(u.username)}</strong>
            <span class="text-muted" style="font-size:.76rem;">Lv. ${u.level || 1} · ${(u.points || 0).toLocaleString('de-DE')} Pkt.</span>
          </span>
        </a>
        <div class="ttt-vs-row-actions">${extraButtons}</div>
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

    // Herausforderung wurde angenommen → direkt in die Partie
    const accepted = (inv.outgoing_accepted || [])[0];
    if (accepted && accepted.match_id) {
      enterMatch(accepted.match_id);
      return;
    }

    // Eingehende Einladungen zuerst
    const incoming = inv.incoming || [];
    const friends = fr.friends || [];
    const outgoing = inv.outgoing || [];

    let html = '';
    if (incoming.length) {
      html += '<div class="ttt-vs-list-head">📥 Einladungen an dich</div>';
      html += incoming.map(function (i) {
        return lobbyRow(i.from,
          `<button class="btn btn-success btn-sm" data-inv="${i.invitation_id}" data-inv-act="accept">🎮 Annehmen &amp; spielen</button>
           <button class="btn btn-ghost btn-sm" data-inv="${i.invitation_id}" data-inv-act="decline">Ablehnen</button>`);
      }).join('');
    }
    if (friends.length) {
      html += '<div class="ttt-vs-list-head">👥 Deine Freunde</div>';
      html += friends.map(function (f) {
        return lobbyRow(f,
          `<button class="btn btn-primary btn-sm" data-challenge="${f.id}">🎮 Herausfordern</button>`);
      }).join('');
    } else if (!incoming.length) {
      html += '<p class="text-muted mb-0">Noch keine Freunde – <a href="friends.php">suche Spieler in der Freundesliste</a>.</p>';
    }
    els.friends.innerHTML = html;

    els.outgoing.innerHTML = outgoing.length
      ? '<div class="ttt-vs-list-head">📤 Warten auf Annahme</div>' + outgoing.map(function (c) {
          return lobbyRow(c.to,
            `<span class="text-muted" style="font-size:.8rem;">🎮 ${esc(c.game_name)}</span>
             <button class="btn btn-ghost btn-sm" data-inv="${c.invitation_id}" data-inv-act="cancel">Abbrechen</button>`);
        }).join('')
      : '<p class="text-muted mb-0" style="font-size:.9rem;">Keine offenen Herausforderungen.</p>';
  }

  /** Lobby-Aktionen (Event-Delegation über beide Listen). */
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
        // stillvolle Auffrischung (Einladungen von Freunden sichtbar machen)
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
      if (S.match && S.match.status !== 'active') { stopMatchPoll(); return; } // beendet → nicht weiter pollen
      if (S.awaitingMove) return; // kein Polling während des eigenen Zugs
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
        els.status.className = 'ttt-status is-done';
        els.status.textContent = res.error;
      }
      return;
    }
    renderMatch(res.match);
  }

  function winLineOf(board) {
    for (let i = 0; i < LINES.length; i++) {
      const l = LINES[i];
      const a = board[l[0]];
      if (a !== '.' && a === board[l[1]] && a === board[l[2]]) return l;
    }
    return null;
  }

  function renderMatch(m) {
    if (!m) return;
    const previousStatus = S.match ? S.match.status : null;
    S.match = m;

    // Kopf: Spieler X vs O
    const px = m.players.X || {};
    const po = m.players.O || {};
    const mySym = m.my_symbol;
    const meRow = function (sym, p) {
      const isMe = sym === mySym;
      const active = m.status === 'active' && m.turn === sym;
      return `
        <div class="ttt-vs-player ${active ? 'active' : ''} ${m.winner_user_id && p.id === m.winner_user_id ? 'winner' : ''}">
          <span class="ttt-vs-sym ${sym === 'X' ? 'sx' : 'so'}">${sym}</span>
          <span class="ttt-vs-player-meta">
            <strong>${esc(p.username || '?')}${isMe ? ' <span class="text-muted">(Du)</span>' : ''}</strong>
            <span class="text-muted" style="font-size:.74rem;">Lv. ${p.level || 1}</span>
          </span>
        </div>`;
    };
    els.bar.innerHTML = meRow('X', px) + '<span class="ttt-vs-sep">vs</span>' + meRow('O', po);

    // Brett
    const line = winLineOf(m.board);
    const boardLocked = m.status !== 'active' || !m.my_turn;
    els.board.classList.toggle('ttt-locked', boardLocked);
    els.board.dataset.turn = m.status === 'active' && m.my_turn ? mySym : '';
    vsCells.forEach(function (cell, i) {
      const v = m.board.charAt(i);
      cell.className = 'ttt-cell' + (v !== '.' ? ' filled' : '');
      cell.textContent = '';
      if (v !== '.') {
        const mark = document.createElement('span');
        mark.className = 'ttt-mark ' + (v === 'X' ? 'ttt-mark-x' : 'ttt-mark-o');
        mark.textContent = v;
        cell.appendChild(mark);
        cell.setAttribute('aria-label', 'Feld ' + (i + 1) + ' – ' + v);
      } else {
        cell.setAttribute('aria-label', 'Feld ' + (i + 1) + ' – leer');
      }
      cell.classList.toggle('ttt-win', !!(line && line.indexOf(i) !== -1));
      cell.classList.toggle('ttt-locked', m.status !== 'active' || !m.my_turn);
    });

    // Status
    const opponent = mySym === 'X' ? po : px;
    if (m.status === 'active') {
      if (m.my_turn) {
        els.status.className = 'ttt-status is-player';
        els.status.innerHTML = 'Du bist am Zug <span class="ttt-sym">(' + mySym + ')</span>';
      } else {
        els.status.className = 'ttt-status is-ai';
        els.status.innerHTML = esc(opponent.username || 'Gegner') + ' ist am Zug<span class="ttt-dots" aria-hidden="true"><i></i><i></i><i></i></span>';
      }
    } else {
      els.status.className = 'ttt-status is-done';
      els.status.textContent = 'Partie beendet';
    }

    // Ende behandeln (einmalig)
    if (m.status !== 'active' && !S.finishedHandled) {
      S.finishedHandled = true;
      showVsResult(m);
    }
    if (m.status === 'active' && previousStatus !== 'active') {
      // Partie neu gestartet (Revanche-Flow) → Panel ausblenden
      els.result.hidden = true;
    }
  }

  function showVsResult(m) {
    const mySym = m.my_symbol;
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

    els.result.className = 'ttt-result ' +
      (m.status === 'aborted' ? 'loss' : !winnerId ? 'draw' : winnerId === P.user.id ? 'win' : 'loss');
    els.resultTitle.textContent = title;

    const myAward = (m.awards || {})[String(P.user.id)] || (m.awards || {})[P.user.id];
    if (myAward && (myAward.points || myAward.xp)) {
      els.resultPoints.textContent = '+' + myAward.points + ' Punkte · +' + myAward.xp + ' XP';
      els.resultPoints.classList.add('has-points');
      P.toast('1v1: +' + myAward.points + ' Punkte', 'success');
    } else if (m.status !== 'aborted') {
      els.resultPoints.textContent = '';
    }
    els.result.hidden = false;
  }

  function onCellClick(idx) {
    if (!S.match || S.match.status !== 'active' || !S.match.my_turn || S.awaitingMove) return;
    if (S.match.board.charAt(idx) !== '.') return;

    S.awaitingMove = true;
    P.post('/match.php', { action: 'move', match_id: S.matchId, cell: idx })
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

  // ------------------------------------------------------------ Einstieg

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }

  // Lobby-Aktionen delegiert binden (einmalig, sobald init lief)
  document.addEventListener('click', function (e) {
    if (S.mode !== 'vs' || !els.friends) return;
    bindLobbyActions(e);
  });
})();
