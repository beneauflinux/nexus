/**
 * NEXUS Arcade – gemeinsame 1v1-Steuerung
 * ============================================================================
 * Lobby, Einladungen, Partie-Polling, Aufgabe, Revanche und Ergebnis-Dialog sind
 * auf den 1v1-Seiten gleich; nur das Brett ist spielspezifisch.
 *
 * Die Spielseite liefert:
 *   Versus.create({
 *     gameKey, prefix, root, moveKey, invalidMessage,
 *     isLegal(m, arg), renderBoard(m, locked), statusNote?(m, mySym)
 *   })
 *
 * `prefix` ist gleichzeitig ID- und Klassenpräfix der 1v1-Bausteine:
 *   rv-tab-ai, rv-mode-ai, rv-vs-lobby … rv-vs-rematch, rv-vs-board,
 *   rv-vs-row, rv-status …
 * `root` ist der Spielcontainer (für die KI-Kopfzeile).
 *
 * Brett-Klicks bindet die Spielseite selbst und ruft `versus.move(arg)`;
 * Züge prüft und wertet der Server (api/match.php).
 */
(function () {
  'use strict';

  const MATCH_POLL_MS = 2500;
  const LOBBY_POLL_MS = 4000;

  const P = window.Platform || {
    isGuest: true,
    get: async function () { return { ok: false }; },
    post: async function () { return { ok: false }; },
    toast: function () {},
    confirm: async function () { return false; },
    miniShowcaseHtml: function () { return ''; },
    userNameHtml: function (user) { return String(user && user.username ? user.username : '?'); },
    titleChipHtml: function () { return ''; },
  };

  const esc = P.escapeHtml || function (s) { return String(s); };
  const userNameHtml = function (u) {
    return typeof P.userNameHtml === 'function' ? P.userNameHtml(u) : esc(u && u.username ? u.username : '?');
  };
  const titleChipHtml = function (u) {
    return typeof P.titleChipHtml === 'function' ? P.titleChipHtml(u) : '';
  };
  const miniShowcaseHtml = function (u) {
    return typeof P.miniShowcaseHtml === 'function' ? P.miniShowcaseHtml(u) : '';
  };
  const Result = window.GameResult;

  window.Versus = { create: create };

  function create(cfg) {
    const p = cfg.prefix;
    const el = function (suffix) { return document.getElementById(p + suffix); };

    const els = {
      hud: cfg.root ? cfg.root.querySelector('.game-topbar .hud') : null,
      tabAi: el('-tab-ai'),
      tabVs: el('-tab-vs'),
      modeAi: el('-mode-ai'),
      modeVs: el('-mode-vs'),
      board: el('-vs-board'),
      lobby: el('-vs-lobby'),
      login: el('-vs-login'),
      match: el('-vs-match'),
      friends: el('-vs-friends'),
      outgoing: el('-vs-outgoing'),
      bar: el('-vs-bar'),
      status: el('-vs-status'),
      resign: el('-vs-resign'),
      lobbyBtn: el('-vs-lobby-btn'),
    };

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

    // ------------------------------------------------------------ Einstieg

    function start() {
      if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
      } else {
        boot();
      }
    }

    function boot() {
      if (!els.tabAi || !els.tabVs || !els.board || !els.match) return;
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
      els.resign.addEventListener('click', onResign);
      els.lobbyBtn.addEventListener('click', backToLobby);

      document.addEventListener('click', function (e) {
        if (S.mode === 'vs') bindLobbyActions(e);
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
      if (els.hud) els.hud.hidden = vs; // Die KI-Kopfzeile gilt nur für den Computer-Modus.

      if (!vs) {
        stopTimers();
        return;
      }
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
    }

    function showPanel(which) {
      els.lobby.hidden = which !== 'lobby';
      els.login.hidden = which !== 'login';
      els.match.hidden = which !== 'match';
    }

    // ------------------------------------------------------------ Lobby

    function lobbyRow(u, extraButtons) {
      const profileHref = '/profile.php?u=' + encodeURIComponent(u.username);
      return `
      <div class="${p}-vs-row">
        <div class="${p}-vs-user">
          <a class="${p}-vs-avatar-link" href="${profileHref}" aria-label="Profil von @${esc(u.username)}">
            <span class="avatar ${esc(u.preset || 'a1')}" style="width:36px;height:36px;font-size:15px;">${esc((u.username || '?').charAt(0).toUpperCase())}</span>
          </a>
          <span class="${p}-vs-user-meta">
            <span class="${p}-vs-user-name-line">
              <a class="${p}-vs-user-name-link" href="${profileHref}"><strong>${userNameHtml(u)}</strong></a>${titleChipHtml(u)}${miniShowcaseHtml(u)}
            </span>
            <span class="text-muted" style="font-size:.76rem;">Lv. ${u.level || 1} · ${(u.points || 0).toLocaleString('de-DE')} Pkt.</span>
          </span>
        </div>
        <div class="${p}-vs-row-actions">${extraButtons}</div>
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
        html += `<div class="${p}-vs-list-head">Einladungen an dich</div>`;
        html += incoming.map(function (i) {
          return lobbyRow(i.from,
            `<button class="btn btn-success btn-sm" data-inv="${i.invitation_id}" data-inv-act="accept">Annehmen &amp; spielen</button>
             <button class="btn btn-ghost btn-sm" data-inv="${i.invitation_id}" data-inv-act="decline">Ablehnen</button>`);
        }).join('');
      }
      if (friends.length) {
        html += `<div class="${p}-vs-list-head">Deine Freunde</div>`;
        html += friends.map(function (f) {
          return lobbyRow(f, `<button class="btn btn-primary btn-sm" data-challenge="${f.id}">Herausfordern</button>`);
        }).join('');
      } else if (!incoming.length) {
        html += '<p class="text-muted mb-0">Noch keine Freunde – <a href="friends.php">suche Spieler in der Freundesliste</a>.</p>';
      }
      els.friends.innerHTML = html;

      els.outgoing.innerHTML = outgoing.length
        ? `<div class="${p}-vs-list-head">Warten auf Annahme</div>` + outgoing.map(function (c) {
            return lobbyRow(c.to,
              `<span class="text-muted" style="font-size:.8rem;">${esc(c.game_name)}</span>
               <button class="btn btn-ghost btn-sm" data-inv="${c.invitation_id}" data-inv-act="cancel">Abbrechen</button>`);
          }).join('')
        : '<p class="text-muted mb-0" style="font-size:.9rem;">Keine offenen Herausforderungen.</p>';
    }

    function bindLobbyActions(e) {
      const challengeBtn = e.target.closest('[data-challenge]');
      if (challengeBtn) {
        challengeBtn.disabled = true;
        P.post('/invites.php', { action: 'send', user_id: Number(challengeBtn.dataset.challenge), game_key: cfg.gameKey })
          .then(function (res) {
            if (res.ok) P.toast(res.message || 'Herausforderung gesendet!', 'success');
            else P.toast(res.error || 'Fehler.', 'error');
          })
          .then(loadLobby)
          .catch(function () { challengeBtn.disabled = false; });
        return;
      }

      const invBtn = e.target.closest('[data-inv]');
      if (!invBtn) return;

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
          return;
        }
        const incomingCount = (res.incoming || []).length;
        if (incomingCount !== S.lastIncomingCount) {
          S.lastIncomingCount = incomingCount;
          loadLobby();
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
      S.matchTimer = setInterval(function () {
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
          els.status.className = p + '-status is-done';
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

      const mySym = m.my_symbol;
      const opponent = mySym === 'X' ? (m.players.O || {}) : (m.players.X || {});
      const locked = m.status !== 'active' || !m.my_turn;

      els.bar.innerHTML = playerRow(m, 'X', m.players.X || {})
        + '<span class="' + p + '-vs-sep">vs</span>'
        + playerRow(m, 'O', m.players.O || {});
      els.board.classList.toggle(p + '-locked', locked);

      if (m.status === 'active') {
        if (m.my_turn) {
          els.status.className = p + '-status is-player';
          els.status.innerHTML = 'Du bist am Zug <span class="' + p + '-sym">(' + mySym + ')</span>'
            + (cfg.statusNote ? cfg.statusNote(m, mySym) : '');
        } else {
          els.status.className = p + '-status is-ai';
          els.status.innerHTML = (opponent.username
              ? userNameHtml(opponent) + (titleChipHtml(opponent) ? ' ' + titleChipHtml(opponent) : '')
              : esc('Gegner'))
            + ' ist am Zug<span class="' + p + '-dots" aria-hidden="true"><i></i><i></i><i></i></span>';
        }
      } else {
        els.status.className = p + '-status is-done';
        els.status.textContent = 'Partie beendet';
      }

      cfg.renderBoard(m, locked);

      if (m.status !== 'active' && !S.finishedHandled) {
        S.finishedHandled = true;
        showResult(m);
      }
      if (m.status === 'active' && previousStatus !== 'active') {
        Result.hide();
      }
    }

    function playerRow(m, sym, player) {
      const isMe = sym === m.my_symbol;
      const active = m.status === 'active' && m.turn === sym;
      const winner = m.winner_user_id && player.id === m.winner_user_id;
      return `
        <div class="${p}-vs-player ${active ? 'active' : ''} ${winner ? 'winner' : ''}">
          <span class="${p}-vs-sym ${sym === 'X' ? 'sx' : 'so'}">${sym}</span>
          <span class="${p}-vs-player-meta">
            <span class="${p}-vs-player-name">
              <strong>${userNameHtml(player)}${isMe ? ' <span class="text-muted">(Du)</span>' : ''}</strong>${titleChipHtml(player)}${miniShowcaseHtml(player)}
            </span>
            <span class="text-muted" style="font-size:.74rem;">Lv. ${player.level || 1}</span>
          </span>
        </div>`;
    }

    function showResult(m) {
      let title;
      let cls;
      if (m.status === 'aborted') {
        title = 'Partie abgelaufen';
        cls = 'is-loss';
      } else if (!m.winner_user_id) {
        title = 'Unentschieden';
        cls = 'is-draw';
      } else if (m.winner_user_id === P.user.id) {
        title = 'Sieg!';
        cls = 'is-win';
      } else {
        title = 'Niederlage';
        cls = 'is-loss';
      }

      const myAward = (m.awards || {})[String(P.user.id)] || (m.awards || {})[P.user.id];
      const opponent = m.my_symbol === 'X' ? (m.players.O || {}) : (m.players.X || {});
      const opponentName = opponent.username || 'deinen Gegner';
      const opponentHtml = '<span class="result-opponent"><strong class="result-opponent-name">'
        + (opponent.username ? userNameHtml(opponent) : esc(opponentName)) + '</strong>'
        + (opponent.username ? titleChipHtml(opponent) : '')
        + (opponent.username ? miniShowcaseHtml(opponent) : '')
        + '</span>';
      if (myAward && (myAward.points || myAward.xp)) {
        P.toast('1v1: +' + myAward.points + ' Punkte', 'success');
      }

      Result.show({
        gameKey: cfg.gameKey,
        tone: cls === 'is-win' ? 'win' : (cls === 'is-draw' ? 'draw' : 'loss'),
        title: title,
        subtitle: (m.status === 'aborted' ? 'Die Partie ist abgelaufen. ' : '')
          + 'Freundschaftsspiel gegen ' + opponentName + '.',
        subtitleHtml: (m.status === 'aborted' ? 'Die Partie ist abgelaufen. ' : '')
          + 'Freundschaftsspiel gegen ' + opponentHtml + '.',
        rewardHtml: Result.rewardHtml(myAward),
        note: m.status !== 'aborted' && !myAward ? 'Für diese Partie wurden keine Punkte vergeben.' : '',
        actions: [
          { label: 'Revanche', variant: 'primary', onClick: onRematch },
          { label: 'Zur Lobby', onClick: backToLobby },
        ],
      });
    }

    function move(arg) {
      const m = S.match;
      if (!m || m.status !== 'active' || !m.my_turn || S.awaitingMove) return;
      if (!cfg.isLegal(m, arg)) {
        P.toast(cfg.invalidMessage, 'error');
        return;
      }

      S.awaitingMove = true;
      const payload = { action: 'move', match_id: S.matchId };
      payload[cfg.moveKey] = arg;
      P.post('/match.php', payload)
        .then(function (res) {
          if (res && res.ok && res.match) renderMatch(res.match);
          else if (res && res.error) {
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
      const res = await P.post('/invites.php', { action: 'send', user_id: opponentId, game_key: cfg.gameKey });
      if (res.ok) {
        P.toast(res.message || 'Revanche angefragt!', 'success');
        backToLobby();
      } else if (res.error) {
        P.toast(res.error, 'error');
      }
    }

    return {
      board: els.board,
      start: start,
      setMode: setMode,
      move: move,
      enterMatch: enterMatch,
      backToLobby: backToLobby,
    };
  }
})();
