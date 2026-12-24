/**
 * NEXUS Arcade – Schach 1v1 gegen Freunde
 * ============================================================================
 * Nutzt die bestehende Multiplayer-Architektur (game_rooms, game_invitations,
 * multiplayer_matches). Der Server ist die Autorität: Er prüft jeden Zug mit
 * der PHP-Regel-Engine, führt die Spieluhr, erkennt Matt/Patt/Remis/Zeit und
 * vergibt Punkte sowie Elo in der gewählten Zeitkategorie.
 *
 * Client-Aufgaben: Lobby, Zeitkontrolle wählen, Polling (2,5 s), Uhr anzeigen,
 * Brettdarstellung, Zug-Vorschläge.
 */
(function () {
  'use strict';

  const P = window.Platform || {
    isGuest: true,
    user: null,
    get: async function () { return { ok: false }; },
    post: async function () { return { ok: false }; },
    toast: function () {},
    confirm: async function () { return false; },
    miniShowcaseHtml: function () { return ''; },
    userNameHtml: function (user) { return String(user && user.username ? user.username : '?'); },
    titleChipHtml: function () { return ''; },
  };
  const userNameHtml = function (u) {
    return typeof P.userNameHtml === 'function' ? P.userNameHtml(u) : escapeHtml(u && u.username ? u.username : '?');
  };
  const titleChipHtml = function (u) {
    return typeof P.titleChipHtml === 'function' ? P.titleChipHtml(u) : '';
  };
  const miniShowcaseHtml = function (u) {
    return typeof P.miniShowcaseHtml === 'function' ? P.miniShowcaseHtml(u) : '';
  };
  const C = window.ChessCore;
  const UI = window.ChessUI;
  if (!C || !UI) return;
  const Result = window.GameResult;

  const GAME_KEY = 'chess';
  const MATCH_POLL_MS = 2500;
  const LOBBY_POLL_MS = 4000;
  const CLOCK_TICK_MS = 200;
  const DEFAULT_TC = { base: 300, inc: 3 };
  const LS = {
    base: 'nexus_chess_vs_base',
    inc: 'nexus_chess_vs_inc',
    friendly: 'nexus_chess_vs_friendly',
  };

  const S = {
    mode: 'ai',
    matchId: null,
    match: null,
    board: null,
    game: null,
    selected: -1,
    targets: [],
    flip: false,
    pollTimer: null,
    lobbyTimer: null,
    clockTimer: null,
    busy: false,
    finishedHandled: false,
    promptOfferFor: null,
    lastIncomingCount: -1,
    tc: { base: DEFAULT_TC.base, inc: DEFAULT_TC.inc },
    customOpen: false,
    friendly: false,
    lobby: { friends: [], incoming: [], outgoing: [] },
    lobbyLoaded: false,
    clockView: null,
    clockSyncedAt: 0,
    clockFired: false,
    backToLobbyMatchId: null,
  };

  let el = {};

  function $(id) { return document.getElementById(id); }

  function tcInfo() {
    return UI.timeControl(S.tc.base, S.tc.inc);
  }

  function loadPrefs() {
    try {
      const base = parseInt(localStorage.getItem(LS.base) || '', 10);
      const inc = parseInt(localStorage.getItem(LS.inc) || '', 10);
      if (base >= 60 && base <= 3600 && base % 60 === 0) S.tc.base = base;
      if (inc >= 0 && inc <= 60) S.tc.inc = inc;
      S.friendly = localStorage.getItem(LS.friendly) === '1';
    } catch (e) { /* localStorage gesperrt */ }
  }

  function savePrefs() {
    try {
      localStorage.setItem(LS.base, String(S.tc.base));
      localStorage.setItem(LS.inc, String(S.tc.inc));
      localStorage.setItem(LS.friendly, S.friendly ? '1' : '0');
    } catch (e) { /* ignore */ }
  }

  function settingsLabel(tc, rated) {
    if (!tc) return 'Ohne Zeitkontrolle';
    return (tc.category_label || tc.category || '') + ' · ' + (tc.label || '') +
      (rated ? ' · Gewertet' : ' · Freundschaftsspiel');
  }

  // ------------------------------------------------------------------ Modus

  function setMode(mode) {
    S.mode = mode;
    const vs = mode === 'vs';
    if (el.tabAi) {
      el.tabAi.classList.toggle('active', !vs);
      el.tabAi.setAttribute('aria-selected', String(!vs));
    }
    if (el.tabVs) {
      el.tabVs.classList.toggle('active', vs);
      el.tabVs.setAttribute('aria-selected', String(vs));
    }
    if (el.modeAi) el.modeAi.hidden = vs;
    if (el.modeVs) el.modeVs.hidden = !vs;

    if (vs) {
      if (P.isGuest) {
        showPanel('login');
        stopTimers();
      } else if (S.matchId && S.match) {
        showPanel('match');
        refreshMatch().catch(function () {});
        startMatchPoll();
        startClockTimer();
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
    if (el.lobby) el.lobby.hidden = which !== 'lobby';
    if (el.login) el.login.hidden = which !== 'login';
    if (el.match) el.match.hidden = which !== 'match';
  }

  // --------------------------------------------------- Zeitkontrolle (Lobby)

  function syncVsControls() {
    const info = tcInfo();
    if (el.timeGroup) {
      let presetActive = false;
      Array.prototype.forEach.call(el.timeGroup.querySelectorAll('[data-base]'), function (b) {
        const match = Number(b.dataset.base) === S.tc.base && Number(b.dataset.inc) === S.tc.inc;
        b.classList.toggle('active', match);
        if (match) presetActive = true;
      });
      const customBtn = el.timeGroup.querySelector('[data-time-custom]');
      if (customBtn) customBtn.classList.toggle('active', !presetActive || S.customOpen);
    }
    if (el.custom) el.custom.hidden = !S.customOpen;
    if (el.minInput) el.minInput.value = String(Math.round(S.tc.base / 60));
    if (el.incInput) el.incInput.value = String(S.tc.inc);
    if (el.ratedMode) {
      Array.prototype.forEach.call(el.ratedMode.querySelectorAll('[data-vs-rated]'), function (b) {
        const rated = b.dataset.vsRated === '1';
        const active = rated !== S.friendly;
        b.classList.toggle('active', active);
        b.setAttribute('aria-pressed', String(active));
      });
    }
    if (el.timeNote) {
      el.timeNote.textContent = info.category_label + ' · ' + info.label +
        (S.friendly ? ' · Freundschaftsspiel' : ' · gewertet');
    }
    document.querySelectorAll('#chess-ratings .chess-rating-item').forEach(function (item) {
      const key = (item.querySelector('[data-chess-rating]') || {}).dataset;
      item.classList.toggle('is-active', !S.friendly && key && key.chessRating === info.category);
    });
  }

  function setTimeControl(base, inc) {
    S.tc.base = Math.min(3600, Math.max(60, Math.round(base / 60) * 60));
    S.tc.inc = Math.min(60, Math.max(0, Math.round(inc)));
    S.customOpen = false;
    savePrefs();
    syncVsControls();
    renderLobby();
  }

  function applyCustomTime() {
    const minutes = parseInt(el.minInput.value, 10);
    const inc = parseInt(el.incInput.value, 10);
    if (!(minutes >= 1 && minutes <= 60)) {
      P.toast('Minuten müssen zwischen 1 und 60 liegen.', 'error');
      el.minInput.focus();
      return;
    }
    if (!(inc >= 0 && inc <= 60)) {
      P.toast('Das Inkrement muss zwischen 0 und 60 Sekunden liegen.', 'error');
      el.incInput.focus();
      return;
    }
    setTimeControl(minutes * 60, inc);
  }

  // ------------------------------------------------------------------ Lobby

  function escapeHtml(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (ch) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch];
    });
  }

  function ratingLine(u, category) {
    const r = u && u.ratings;
    if (!r) return '';
    if (r.provisional) return 'Elo: noch nicht eingeschätzt';
    const cat = category || tcInfo().category;
    const label = UI.timeCategoryLabel(cat);
    const value = r[cat] !== undefined ? r[cat] : r.overall;
    return 'Elo Ø ' + r.overall + ' · ' + label + ' ' + value;
  }

  function lobbyRow(u, buttons, extraHtml, category) {
    const profileHref = 'profile.php?u=' + encodeURIComponent(u.username);
    return '' +
      '<div class="chess-vs-row">' +
        '<div class="chess-vs-user">' +
          '<a class="chess-vs-avatar-link" href="' + profileHref + '" aria-label="Profil von @' + escapeHtml(u.username) + '">' +
            '<span class="avatar ' + (u.preset || 'a1') + '" style="width:36px;height:36px;font-size:15px;">' +
              (u.username || '?').charAt(0).toUpperCase() +
            '</span>' +
          '</a>' +
          '<span class="chess-vs-user-meta">' +
            '<span class="chess-vs-user-name-row">' +
              '<a class="chess-vs-user-name-link" href="' + profileHref + '"><strong>' + userNameHtml(u) + '</strong></a>' + titleChipHtml(u) + miniShowcaseHtml(u) +
            '</span>' +
            '<span class="text-muted" style="font-size:.76rem;">' + escapeHtml(ratingLine(u, category)) + '</span>' +
            (extraHtml ? '<span class="chess-vs-extra">' + extraHtml + '</span>' : '') +
          '</span>' +
        '</div>' +
        '<div class="chess-vs-row-actions">' + buttons + '</div>' +
      '</div>';
  }

  async function loadLobby() {
    if (S.mode !== 'vs' || S.matchId) return;
    const [fr, inv] = await Promise.all([
      P.get('/friends.php?action=list'),
      P.get('/invites.php?action=list'),
    ]);
    if (!fr || !inv || !fr.ok || !inv.ok) {
      el.friends.innerHTML = '<p class="text-muted mb-0">Freundesliste konnte nicht geladen werden.</p>';
      el.outgoing.innerHTML = '';
      return;
    }

    const accepted = (inv.outgoing_accepted || [])[0];
    if (accepted && accepted.match_id &&
        String(accepted.match_id) !== String(S.backToLobbyMatchId)) {
      enterMatch(accepted.match_id);
      return;
    }

    S.lobby = {
      friends: fr.friends || [],
      incoming: inv.incoming || [],
      outgoing: inv.outgoing || [],
      accepted: inv.outgoing_accepted || [],
    };
    S.lobbyLoaded = true;
    renderLobby();
  }

  function renderLobby() {
    if (!S.lobbyLoaded || !el.friends) return;
    const incoming = S.lobby.incoming || [];
    const friends = S.lobby.friends || [];
    const outgoing = S.lobby.outgoing || [];
    const accepted = S.lobby.accepted || [];
    const cat = tcInfo().category;

    let html = '';
    if (accepted.length) {
      html += '<div class="chess-vs-list-head">Laufende Partie</div>';
      html += accepted.map(function (c) {
        const meta = '<span class="chess-vs-tag">' + escapeHtml(settingsLabel(c.time_control, c.rated)) + '</span>';
        return lobbyRow(c.to,
          '<button class="btn btn-primary btn-sm" data-resume="' + c.match_id + '">Fortsetzen</button>',
          meta,
          c.time_control ? c.time_control.category : cat);
      }).join('');
    }
    if (incoming.length) {
      html += '<div class="chess-vs-list-head">Einladungen an dich</div>';
      html += incoming.map(function (i) {
        const meta = '<span class="chess-vs-tag">' + escapeHtml(settingsLabel(i.time_control, i.rated)) + '</span>';
        return lobbyRow(i.from,
          '<button class="btn btn-success btn-sm" data-inv="' + i.invitation_id + '" data-inv-act="accept">Annehmen</button>' +
          '<button class="btn btn-ghost btn-sm" data-inv="' + i.invitation_id + '" data-inv-act="decline">Ablehnen</button>',
          meta,
          i.time_control ? i.time_control.category : cat);
      }).join('');
    }
    if (friends.length) {
      html += '<div class="chess-vs-list-head">Deine Freunde</div>';
      html += friends.map(function (f) {
        return lobbyRow(f,
          '<button class="btn btn-primary btn-sm" data-challenge="' + f.id + '">Herausfordern</button>',
          '', cat);
      }).join('');
    } else if (!incoming.length) {
      html += '<p class="text-muted mb-0">Noch keine Freunde – <a href="friends.php">suche Spieler in der Freundesliste</a>.</p>';
    }
    el.friends.innerHTML = html;

    el.outgoing.innerHTML = outgoing.length
      ? '<div class="chess-vs-list-head">Warten auf Annahme</div>' + outgoing.map(function (c) {
          const meta = '<span class="chess-vs-tag">' + escapeHtml(settingsLabel(c.time_control, c.rated)) + '</span>';
          return lobbyRow(c.to,
            '<button class="btn btn-ghost btn-sm" data-inv="' + c.invitation_id + '" data-inv-act="cancel">Abbrechen</button>',
            meta,
            c.time_control ? c.time_control.category : cat);
        }).join('')
      : '<p class="text-muted mb-0" style="font-size:.9rem;">Keine offenen Herausforderungen.</p>';
  }

  function bindLobbyActions(e) {
    const resumeBtn = e.target.closest('[data-resume]');
    if (resumeBtn) {
      enterMatch(Number(resumeBtn.dataset.resume));
      return;
    }

    const challengeBtn = e.target.closest('[data-challenge]');
    if (challengeBtn) {
      challengeBtn.disabled = true;
      P.post('/invites.php', {
        action: 'send',
        user_id: Number(challengeBtn.dataset.challenge),
        game_key: GAME_KEY,
        rated: !S.friendly,
        time_control: {
          base_seconds: S.tc.base,
          increment_seconds: S.tc.inc,
        },
      }).then(function (res) {
        if (res && res.ok) P.toast(res.message || 'Herausforderung gesendet!', 'success');
        else P.toast((res && res.error) || 'Fehler.', 'error');
      }).then(loadLobby)
        .catch(function () { challengeBtn.disabled = false; });
      return;
    }

    const invBtn = e.target.closest('[data-inv]');
    if (invBtn) {
      const act = invBtn.dataset.invAct;
      invBtn.disabled = true;
      P.post('/invites.php', { action: act, invitation_id: Number(invBtn.dataset.inv) })
        .then(async function (res) {
          if (!res || !res.ok) {
            P.toast((res && res.error) || 'Fehler.', 'error');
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
      const res = await P.get('/invites.php?action=list').catch(function () { return null; });
      if (!res || !res.ok) return;
      const accepted = (res.outgoing_accepted || [])[0];
      if (accepted && accepted.match_id &&
          String(accepted.match_id) !== String(S.backToLobbyMatchId)) {
        P.toast('Deine Herausforderung wurde angenommen!', 'success');
        enterMatch(accepted.match_id);
        return;
      }
      const count = (res.incoming || []).length;
      if (count !== S.lastIncomingCount) {
        S.lastIncomingCount = count;
        loadLobby();
      }
    }, LOBBY_POLL_MS);
  }

  // ------------------------------------------------------------------ Partie

  function enterMatch(matchId) {
    S.matchId = matchId;
    S.match = null;
    S.finishedHandled = false;
    S.promptOfferFor = null;
    S.backToLobbyMatchId = null;
    S.game = new C.Game();
    S.selected = -1;
    S.targets = [];
    S.clockView = null;
    S.clockSyncedAt = 0;
    S.clockFired = false;
    if (P) P.currentMatchId = matchId;
    showPanel('match');
    stopTimers();
    Result.hide();
    startClockTimer();
    refreshMatch().then(startMatchPoll).catch(function () { startMatchPoll(); });
  }

  function startMatchPoll() {
    stopMatchPoll();
    S.pollTimer = setInterval(function () {
      if (S.mode !== 'vs' || !S.matchId) return;
      if (S.match && S.match.status !== 'active') return;
      if (S.busy) return;
      refreshMatch().catch(function () {});
    }, MATCH_POLL_MS);
  }

  function stopMatchPoll() {
    if (S.pollTimer) { clearInterval(S.pollTimer); S.pollTimer = null; }
  }

  function startClockTimer() {
    stopClockTimer();
    S.clockTimer = setInterval(renderClocks, CLOCK_TICK_MS);
  }

  function stopClockTimer() {
    if (S.clockTimer) { clearInterval(S.clockTimer); S.clockTimer = null; }
  }

  function stopTimers() {
    stopMatchPoll();
    stopClockTimer();
    if (S.lobbyTimer) { clearInterval(S.lobbyTimer); S.lobbyTimer = null; }
  }

  async function refreshMatch() {
    if (!S.matchId) return;
    const res = await P.get('/match.php?action=state&match_id=' + encodeURIComponent(S.matchId));
    if (!res || !res.ok) {
      if (res && res.error && el.status) {
        el.status.className = 'chess-status is-done';
        el.status.textContent = res.error;
      }
      return;
    }
    S.clockView = res.match && res.match.clock ? res.match.clock : null;
    S.clockSyncedAt = performance.now();
    S.clockFired = false;
    renderMatch(res.match);
  }

  function rebuildLocalGame(moves) {
    const g = new C.Game();
    for (const m of moves || []) {
      const from = C.squareIndex(m.from);
      const to = C.squareIndex(m.to);
      if (from < 0 || to < 0) break;
      if (!g.move(from, to, m.promo)) break;
    }
    return g;
  }

  function renderMatch(m) {
    if (!m || m.game_key !== 'chess') return;
    const previousStatus = S.match ? S.match.status : null;
    S.match = m;
    if (m.my_ratings) UI.updateRatings(m.my_ratings);
    if (m.clock) {
      S.clockView = m.clock;
      S.clockSyncedAt = performance.now();
    }

    if (!S.flip && m.my_color === 'b') S.flip = true;
    if (S.flip && m.my_color === 'w' && !S.userFlipped) S.flip = false;
    if (S.board.isFlipped() !== S.flip) S.board.setFlip(S.flip);

    // Lokale Partie für SAN-Zugliste und geschlagene Figuren
    const local = rebuildLocalGame(m.moves);
    S.game = local;

    const pos = C.parseFen(m.fen);
    const myTurn = !!m.my_turn && m.status === 'active';
    if (!myTurn) { S.selected = -1; S.targets = []; }

    let checkSquare = -1;
    if (m.in_check) {
      const k = pos.turn === 'w' ? 'K' : 'k';
      for (let i = 0; i < 64; i++) if (pos.board[i] === k) { checkSquare = i; break; }
    }

    S.board.render({
      pos: pos,
      lastMove: m.last || null,
      selected: S.selected,
      targets: S.targets,
      checkSquare: checkSquare,
      locked: !myTurn,
    });

    renderPlayers(m);
    renderMeta(m);
    renderClocks();
    UI.renderMoves(el.moves, el.movesEmpty, local.moves, local.moves.length - 1);
    if (el.moveCount) el.moveCount.textContent = String((m.moves || []).length);

    const me = m.players[m.my_color] || {};
    const oppColor = m.my_color === 'w' ? 'b' : 'w';
    const opp = m.players[oppColor] || {};
    // captured[farbe] = Figuren dieser Farbe, die geschlagen wurden
    if (el.capturedMe) UI.renderCaptured(el.capturedMe, local.captured[oppColor] || [], oppColor);
    if (el.capturedOpp) UI.renderCaptured(el.capturedOpp, local.captured[m.my_color] || [], m.my_color);

    // Status
    el.status.className = 'chess-status';
    if (m.status === 'active') {
      if (m.draw_offer && Number(m.draw_offer) !== Number(P.user && P.user.id)) {
        el.status.classList.add('is-ai');
        el.status.innerHTML = (opp.username ? userNameHtml(opp) + (titleChipHtml(opp) ? ' ' + titleChipHtml(opp) : '') : escapeHtml('Gegner')) + ' bietet Remis an …';
        if (S.promptOfferFor !== m.draw_offer) {
          S.promptOfferFor = m.draw_offer;
          askDrawResponse(m);
        }
      } else if (m.draw_offer) {
        el.status.classList.add('is-ai');
        el.status.innerHTML = 'Remis angeboten – warte auf ' + (opp.username ? userNameHtml(opp) + (titleChipHtml(opp) ? ' ' + titleChipHtml(opp) : '') : escapeHtml('Gegner')) + ' …';
      } else if (myTurn) {
        if (m.in_check) {
          el.status.classList.add('is-check');
          el.status.textContent = 'Schach! Du bist am Zug.';
        } else {
          el.status.textContent = 'Du bist am Zug (' + (m.my_color === 'w' ? 'Weiß' : 'Schwarz') + ').';
        }
      } else {
        el.status.classList.add('is-ai');
        el.status.innerHTML = (opp.username ? userNameHtml(opp) + (titleChipHtml(opp) ? ' ' + titleChipHtml(opp) : '') : escapeHtml('Gegner')) + ' ist am Zug …';
      }
    } else {
      el.status.classList.add('is-done');
      el.status.textContent = 'Partie beendet' + (m.result_text ? ' – ' + m.result_text : '');
    }

    if (el.draw) {
      const mine = m.draw_offer && Number(m.draw_offer) === Number(P.user && P.user.id);
      el.draw.textContent = mine ? 'Remis zurückziehen' : 'Remis anbieten';
      el.draw.disabled = m.status !== 'active';
    }
    if (el.resign) el.resign.disabled = m.status !== 'active';

    if (m.status !== 'active' && !S.finishedHandled) {
      S.finishedHandled = true;
      S.clockView = null;
      showResult(m);
      stopMatchPoll();
    }
    if (m.status === 'active' && previousStatus && previousStatus !== 'active') {
      Result.hide();
    }
    if (m.status !== 'active') stopClockTimer();
  }

  function renderPlayers(m) {
    const order = S.flip ? ['w', 'b'] : ['b', 'w'];
    const category = m.time_control ? m.time_control.category : 'overall';
    el.bar.innerHTML = order.map(function (color) {
      const p = m.players[color] || {};
      const isMe = color === m.my_color;
      const active = m.status === 'active' && m.turn === color;
      const rating = p.ratings ? (p.ratings[category] !== undefined ? p.ratings[category] : p.ratings.overall) : null;
      return '<div class="chess-vs-player ' + (active ? 'active' : '') + '">' +
        '<span class="chess-vs-color ' + color + '" aria-hidden="true">' + (color === 'w' ? '♔' : '♚') + '</span>' +
        '<span class="chess-player-meta">' +
          '<span class="chess-vs-user-name">' +
            '<span class="chess-vs-user-name-text">' + userNameHtml(p) + (isMe ? ' <span class="text-muted">(Du)</span>' : '') + '</span>' +
            titleChipHtml(p) + miniShowcaseHtml(p) +
          '</span>' +
          '<span class="text-muted" style="font-size:.72rem;">' +
            (color === 'w' ? 'Weiß' : 'Schwarz') +
            (rating !== null ? ' · ' + (m.time_control ? UI.timeCategoryLabel(category) : 'Elo') + ' ' + rating : '') +
          '</span>' +
        '</span>' +
        (m.clock ? '<span class="chess-clock" data-clock-color="' + color + '">' +
          UI.formatClock(color === 'w' ? m.clock.w_ms : m.clock.b_ms) + '</span>' : '') +
      '</div>';
    }).join('<span class="chess-vs-sep">vs</span>');
  }

  function renderMeta(m) {
    if (!el.meta) return;
    const tc = m.time_control;
    let text = settingsLabel(tc, m.rated);
    if (tc && m.my_ratings) {
      const cat = tc.category;
      text += ' · Dein ' + (tc.category_label || '') + '-Elo: ' + (m.my_ratings[cat] !== undefined ? m.my_ratings[cat] : m.my_ratings.overall);
    }
    el.meta.textContent = text;
  }

  function renderClocks() {
    const m = S.match;
    if (!m || !S.clockView) return;
    const view = S.clockView;
    const elapsed = view.running ? Math.max(0, performance.now() - S.clockSyncedAt) : 0;
    let flagged = false;
    ['w', 'b'].forEach(function (color) {
      const node = document.querySelector('#chess-vs-bar [data-clock-color="' + color + '"]');
      if (!node) return;
      let ms = Number(color === 'w' ? view.w_ms : view.b_ms) || 0;
      if (view.running === color) ms = Math.max(0, ms - elapsed);
      node.textContent = UI.formatClock(ms);
      node.classList.toggle('is-low', ms <= 30000 && m.status === 'active');
      node.classList.toggle('is-running', view.running === color && m.status === 'active');
      if (ms <= 0 && view.running === color) flagged = true;
    });

    if (flagged && !S.clockFired && m.status === 'active') {
      S.clockFired = true;
      refreshMatch().catch(function () {});
    }
  }

  function showResult(m) {
    const winner = m.winner_user_id;
    let outcome;
    if (m.status === 'aborted') outcome = 'draw';
    else if (!winner) outcome = 'draw';
    else outcome = Number(winner) === Number(P.user && P.user.id) ? 'win' : 'loss';

    const titles = { win: 'Sieg!', loss: 'Niederlage', draw: 'Remis' };
    const myAward = (m.awards || {})[String(P.user && P.user.id)] || (m.awards || {})[P.user && P.user.id];
    let note = '';
    if (m.status === 'aborted') {
      note = 'Die Partie wurde abgebrochen (keine Wertung).';
    } else {
      const eloMap = m.elo || {};
      const info = eloMap[String(P.user && P.user.id)] || eloMap[P.user && P.user.id];
      if (info) {
        const d = Number(info.delta) || 0;
        note = info.category_label + '-Elo: ' + info.before + ' → ' + info.after +
          ' (' + (d > 0 ? '+' : '') + d + ')';
      } else if (m.rated === false) {
        note = 'Freundschaftsspiel – Elo unverändert.';
      }
    }

    const myColor = m.my_color === 'w' ? 'Weiß' : 'Schwarz';
    const opponent = (m.players && (m.my_color === 'w' ? m.players.b : m.players.w)) || {};
    const opponentName = opponent.username || 'Gegner';
    const opponentHtml = '<span class="result-opponent"><span class="result-opponent-name">'
      + (opponent.username ? userNameHtml(opponent) : escapeHtml(opponentName)) + '</span>'
      + (opponent.username ? titleChipHtml(opponent) : '')
      + (opponent.username ? miniShowcaseHtml(opponent) : '')
      + '</span>';
    const tc = m.time_control || S.tc;
    Result.show({
      gameKey: GAME_KEY,
      tone: outcome === 'win' ? 'win' : (outcome === 'draw' ? 'draw' : 'loss'),
      title: titles[outcome],
      subtitle: m.status === 'aborted'
        ? 'Die Partie ist abgelaufen.'
        : (m.result_text || '') + (m.result ? ' · ' + m.result : ''),
      stats: [
        { label: 'Gegner', valueHtml: opponentHtml },
        { label: 'Deine Farbe', value: myColor },
        { label: 'Zeit', value: Math.round((Number(tc.base_seconds) || 0) / 60) + '+' + (Number(tc.increment_seconds) || 0) },
      ],
      rewardHtml: Result.rewardHtml(myAward),
      note: note,
      actions: [
        { label: 'Revanche', variant: 'primary', onClick: onRematch },
        { label: 'Zur Lobby', onClick: backToLobby },
      ],
    });
    if (myAward) P.toast('1v1: +' + myAward.points + ' Punkte', 'success');
  }

  async function askDrawResponse(m) {
    const opp = m.players[m.my_color === 'w' ? 'b' : 'w'] || {};
    const ok = await P.confirm(
      (opp.username || 'Dein Gegner') + ' bietet Remis an. Annehmen?',
      { ok: 'Remis annehmen', cancel: 'Weiterspielen' }
    );
    await sendDraw(ok ? 'accept' : 'decline');
  }

  // ------------------------------------------------------------------ Züge

  function onSquare(i) {
    if (!S.match || S.match.status !== 'active' || !S.match.my_turn || S.busy) return;
    const pos = C.parseFen(S.match.fen);

    const target = S.targets.find(function (t) { return t.to === i; });
    if (target && S.selected >= 0) {
      if (target.promotion) askPromotion(S.selected, i);
      else sendMove(S.selected, i, null);
      return;
    }

    const p = pos.board[i];
    if (p !== '.' && C.colorOf(p) === S.match.my_color) {
      S.selected = i;
      S.targets = C.generateMoves(pos).filter(function (m) { return m.from === i; });
    } else {
      S.selected = -1;
      S.targets = [];
    }
    S.board.render({
      pos: pos,
      lastMove: S.match.last || null,
      selected: S.selected,
      targets: S.targets,
      checkSquare: -1,
      locked: false,
    });
  }

  function askPromotion(from, to) {
    el.promo.hidden = false;
    el.promoOptions.innerHTML = '';
    ['Q', 'R', 'B', 'N'].forEach(function (q) {
      const b = document.createElement('button');
      b.type = 'button';
      b.innerHTML = '<span class="chess-piece ' + S.match.my_color + '">' + UI.pieceHtml(S.match.my_color, q) + '</span>';
      b.setAttribute('aria-label', { Q: 'Dame', R: 'Turm', B: 'Läufer', N: 'Springer' }[q]);
      b.addEventListener('click', function () {
        el.promo.hidden = true;
        sendMove(from, to, q);
      });
      el.promoOptions.appendChild(b);
    });
  }

  async function sendMove(from, to, promo) {
    if (S.busy) return;
    S.busy = true;
    S.selected = -1;
    S.targets = [];
    try {
      const res = await P.post('/match.php', {
        action: 'move',
        match_id: S.matchId,
        from: C.squareName(from),
        to: C.squareName(to),
        promo: promo || null,
      });
      if (res && res.ok && res.match) {
        S.clockView = res.match.clock || null;
        S.clockSyncedAt = performance.now();
        renderMatch(res.match);
      } else {
        P.toast((res && res.error) || 'Zug konnte nicht übertragen werden.', 'error');
        await refreshMatch();
      }
    } catch (e) {
      P.toast('Netzwerkfehler – Zug wurde evtl. nicht übertragen.', 'error');
      await refreshMatch();
    } finally {
      S.busy = false;
    }
  }

  async function sendDraw(response) {
    if (!S.match || S.match.status !== 'active') return;
    const res = await P.post('/match.php', { action: 'draw', match_id: S.matchId, response: response });
    if (res && res.ok && res.match) {
      S.clockView = res.match.clock || null;
      S.clockSyncedAt = performance.now();
      renderMatch(res.match);
    } else if (res && res.error) P.toast(res.error, 'error');
  }

  async function onDrawClick() {
    if (!S.match || S.match.status !== 'active') return;
    const mine = S.match.draw_offer && Number(S.match.draw_offer) === Number(P.user && P.user.id);
    if (mine) {
      await sendDraw('decline');
      return;
    }
    const ok = await P.confirm('Dem Gegner ein Remis anbieten?', { ok: 'Anbieten', cancel: 'Abbrechen' });
    if (ok) await sendDraw('offer');
  }

  async function onResign() {
    if (!S.match || S.match.status !== 'active') return;
    const ok = await P.confirm('Wirklich aufgeben? Dein Gegner gewinnt damit.', { ok: 'Aufgeben', cancel: 'Weiterspielen' });
    if (!ok) return;
    const res = await P.post('/match.php', { action: 'resign', match_id: S.matchId });
    if (res && res.ok && res.match) {
      S.clockView = res.match.clock || null;
      S.clockSyncedAt = performance.now();
      renderMatch(res.match);
    } else if (res && res.error) P.toast(res.error, 'error');
  }

  function backToLobby() {
    stopTimers();
    S.backToLobbyMatchId = S.matchId;
    S.matchId = null;
    S.match = null;
    S.clockView = null;
    S.selected = -1;
    S.targets = [];
    if (P) P.currentMatchId = null;
    if (P.isGuest) { showPanel('login'); return; }
    showPanel('lobby');
    loadLobby();
    startLobbyPoll();
  }

  async function onRematch() {
    if (!S.match || !S.match.opponent_id) return;
    const tc = S.match.time_control;
    const res = await P.post('/invites.php', {
      action: 'send',
      user_id: S.match.opponent_id,
      game_key: GAME_KEY,
      rated: !!(S.match.rated),
      time_control: tc ? {
        base_seconds: tc.base_seconds,
        increment_seconds: tc.increment_seconds,
      } : {
        base_seconds: S.tc.base,
        increment_seconds: S.tc.inc,
      },
    });
    if (res && res.ok) {
      P.toast(res.message || 'Revanche angefragt!', 'success');
      backToLobby();
    } else if (res && res.error) {
      P.toast(res.error, 'error');
    }
  }

  // ------------------------------------------------------------------- Init

  function bind() {
    el = {
      tabAi: $('chess-tab-ai'),
      tabVs: $('chess-tab-vs'),
      modeAi: $('chess-mode-ai'),
      modeVs: $('chess-mode-vs'),
      lobby: $('chess-vs-lobby'),
      login: $('chess-vs-login'),
      match: $('chess-vs-match'),
      friends: $('chess-vs-friends'),
      outgoing: $('chess-vs-outgoing'),
      bar: $('chess-vs-bar'),
      meta: $('chess-vs-meta'),
      boardEl: $('chess-vs-board'),
      status: $('chess-vs-status'),
      moves: $('chess-vs-moves'),
      movesEmpty: $('chess-vs-moves-empty'),
      moveCount: $('chess-vs-move-count'),
      capturedMe: null,
      capturedOpp: null,
      draw: $('chess-vs-draw'),
      resign: $('chess-vs-resign'),
      flip: $('chess-vs-flip'),
      lobbyBtn: $('chess-vs-lobby-btn'),
      promo: $('chess-vs-promo'),
      promoOptions: $('chess-vs-promo-options'),
      timeGroup: $('chess-vs-time-group'),
      custom: $('chess-vs-custom'),
      minInput: $('chess-vs-min'),
      incInput: $('chess-vs-inc'),
      applyCustom: $('chess-vs-apply'),
      ratedMode: $('chess-vs-rated-mode'),
      timeNote: $('chess-vs-time-note'),
    };
    if (!el.tabAi || !el.tabVs || !el.boardEl) return false;

    S.board = UI.createBoard(el.boardEl, { onSquare: onSquare });

    el.tabAi.addEventListener('click', function () { setMode('ai'); });
    el.tabVs.addEventListener('click', function () { setMode('vs'); });
    el.resign.addEventListener('click', onResign);
    el.draw.addEventListener('click', onDrawClick);
    el.lobbyBtn.addEventListener('click', backToLobby);
    el.flip.addEventListener('click', function () {
      S.flip = !S.flip;
      S.userFlipped = true;
      S.board.setFlip(S.flip);
      if (S.match) {
        renderPlayers(S.match);
        renderClocks();
      }
    });

    if (el.timeGroup) {
      el.timeGroup.addEventListener('click', function (e) {
        const timeBtn = e.target.closest('[data-base]');
        if (timeBtn) {
          setTimeControl(Number(timeBtn.dataset.base), Number(timeBtn.dataset.inc));
          return;
        }
        const customBtn = e.target.closest('[data-time-custom]');
        if (customBtn) {
          S.customOpen = !S.customOpen;
          syncVsControls();
          if (S.customOpen && el.minInput) el.minInput.focus();
        }
      });
    }
    if (el.applyCustom) el.applyCustom.addEventListener('click', applyCustomTime);
    [el.minInput, el.incInput].forEach(function (input) {
      if (!input) return;
      input.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
          e.preventDefault();
          applyCustomTime();
        }
      });
    });
    if (el.ratedMode) {
      el.ratedMode.addEventListener('click', function (e) {
        const btn = e.target.closest('[data-vs-rated]');
        if (!btn) return;
        S.friendly = btn.dataset.vsRated === '0';
        savePrefs();
        syncVsControls();
        renderLobby();
      });
    }

    document.addEventListener('click', function (e) {
      if (S.mode !== 'vs' || !el.friends) return;
      bindLobbyActions(e);
    });
    return true;
  }

  function init() {
    if (!bind()) return;
    loadPrefs();
    syncVsControls();

    const params = new URLSearchParams(window.location.search);
    const m = parseInt(params.get('match'), 10);
    if (m && !P.isGuest) {
      setMode('vs');
      S.board.setFlip(true); // Farbe kommt aus dem Match-Payload
      enterMatch(m);
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
