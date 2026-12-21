/**
 * NEXUS Arcade – Wörtle
 * ============================================================
 * Der Client kennt die Lösung nicht: Jede Vermutung geht an
 * api/wordle-guess.php, zurück kommt nur das Muster (grün/gelb/grau).
 * Am Ende wird die Runde mit submit-score.php gewertet – der Server liest
 * die Versuche aus seinem eigenen Zustand.
 *
 * Vanilla JS · nutzt window.Platform für Session, Punkte & Toasts.
 */
(function () {
  'use strict';

  const root = document.querySelector('.gp-wordle');
  if (!root) return;

  const P = window.Platform || {
    isGuest: true,
    post: async function () { return { ok: false, error: 'Keine Verbindung.' }; },
    get: async function () { return { ok: false }; },
    submitResult: async function () { return null; },
    toast: function () {},
    url: function (path) { return '/' + path; },
  };
  const $ = function (id) { return document.getElementById(id); };
  const Result = window.GameResult;

  const LEN = 5;
  const MAX = 6;
  // Deutsche QWERTZ-Reihen: Ü rechts neben P, Ö und Ä rechts neben L.
  const LAYOUT = [
    'qwertzuiopü'.split(''),
    'asdfghjklöä'.split(''),
    ['enter'].concat('yxcvbnm'.split('')).concat(['back']),
  ];

  const board = $('wd-board');
  const keysEl = $('wd-keys');
  if (!board || !keysEl) return;

  const S = {
    token: null,
    rows: [],          // [{ word: 'apfel', pattern: ['g','y',...] }]
    entry: '',
    status: 'idle',    // idle | active | won | lost
    daily: false,
    answer: null,
    busy: false,
    keyStates: {},     // Buchstabe → 'g' | 'y' | 'x'
    keyEls: {},
  };

  // ---------------------------------------------------------------- Rendering

  function labelFor(word, pattern) {
    const parts = [];
    const names = { g: 'richtige Stelle', y: 'im Wort', x: 'nicht enthalten' };
    for (let i = 0; i < word.length; i++) {
      parts.push(word[i].toUpperCase() + ' ' + (names[pattern[i]] || ''));
    }
    return parts.join(', ');
  }

  function renderBoard() {
    board.innerHTML = '';
    for (let r = 0; r < MAX; r++) {
      const row = document.createElement('div');
      row.className = 'wd-row';
      row.setAttribute('role', 'row');
      const data = S.rows[r];
      for (let c = 0; c < LEN; c++) {
        const tile = document.createElement('div');
        tile.className = 'wd-tile';
        tile.setAttribute('role', 'gridcell');
        let ch = '';
        if (data) {
          ch = data.word[c] || '';
          if (data.pattern && data.pattern[c]) tile.classList.add(data.pattern[c]);
          tile.setAttribute('aria-label', labelFor(data.word, data.pattern || []));
        } else if (r === S.rows.length && S.status === 'active') {
          ch = S.entry[c] || '';
          if (ch) tile.classList.add('filled');
        }
        tile.textContent = ch.toUpperCase();
        row.appendChild(tile);
      }
      board.appendChild(row);
    }
  }

  function buildKeys() {
    keysEl.innerHTML = '';
    S.keyEls = {};
    LAYOUT.forEach(function (line) {
      const row = document.createElement('div');
      row.className = 'wd-keyrow';
      line.forEach(function (k) {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'wd-key' + (k.length > 1 ? ' wide' : '');
        btn.setAttribute('data-key', k);
        btn.textContent = k === 'enter' ? 'Enter' : (k === 'back' ? '⌫' : k);
        btn.disabled = true;
        if (k.length === 1) S.keyEls[k] = btn;
        row.appendChild(btn);
      });
      keysEl.appendChild(row);
    });

    keysEl.addEventListener('click', function (ev) {
      const btn = ev.target.closest('.wd-key');
      if (!btn || btn.disabled) return;
      handleKey(btn.getAttribute('data-key'));
    });
  }

  function paintKey(letter, state) {
    const btn = S.keyEls[letter];
    if (!btn || !state) return;
    const rank = { g: 3, y: 2, x: 1 };
    const prev = S.keyStates[letter];
    if (prev && rank[prev] >= rank[state]) return;
    S.keyStates[letter] = state;
    btn.classList.remove('g', 'y', 'x');
    btn.classList.add(state);
  }

  function resetKeys() {
    S.keyStates = {};
    Object.keys(S.keyEls).forEach(function (k) {
      S.keyEls[k].classList.remove('g', 'y', 'x');
    });
  }

  function setKeysEnabled(on) {
    Object.keys(S.keyEls).forEach(function (k) { S.keyEls[k].disabled = !on; });
    keysEl.querySelectorAll('[data-key="enter"], [data-key="back"]').forEach(function (b) {
      b.disabled = !on;
    });
  }

  function setMessage(text) {
    const el = $('wd-message');
    if (el) el.textContent = text;
  }

  function updateHud() {
    const attempts = $('wd-attempts');
    if (attempts) attempts.textContent = S.status === 'idle' ? '–/6' : (S.rows.length + '/' + MAX);
    const mode = $('wd-mode');
    if (mode) mode.textContent = S.daily ? 'Tagesrätsel' : 'Frei';
  }

  function updateControls() {
    const start = $('wd-start');
    const restart = $('wd-restart');
    const running = S.status === 'active';
    if (start) {
      start.hidden = S.status !== 'idle';
      start.disabled = running;
    }
    if (restart) restart.hidden = S.status === 'idle' || running;
  }

  // ---------------------------------------------------------------- Verlauf

  const historyList = $('wd-history-list');
  const historyEmpty = $('wd-history-empty');
  let historyRequest = 0;

  function formatHistoryDate(value) {
    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(value || ''));
    return m ? m[3] + '.' + m[2] + '.' : '';
  }

  function renderHistory(rounds) {
    if (!historyList || !historyEmpty) return;
    historyList.innerHTML = '';
    const items = [];

    (Array.isArray(rounds) ? rounds : []).forEach(function (round) {
      const word = String((round && round.word) || '').toUpperCase();
      if (!word) return;
      const attempts = Math.max(0, parseInt(round.attempts, 10) || 0);
      const metaParts = [attempts + '/' + MAX, round.daily ? 'Tagesrätsel' : 'Frei'];
      const date = formatHistoryDate(round.finished_at);
      if (date) metaParts.push(date);

      const item = document.createElement('li');
      item.className = 'wd-history-item';

      const badge = document.createElement('span');
      badge.className = 'wd-history-badge ' + (round.solved ? 'win' : 'loss');
      badge.textContent = round.solved ? 'Gelöst' : 'Verloren';

      const wordEl = document.createElement('strong');
      wordEl.className = 'wd-history-word';
      wordEl.textContent = word;

      const meta = document.createElement('span');
      meta.className = 'wd-history-meta';
      meta.textContent = metaParts.join(' · ');

      item.appendChild(badge);
      item.appendChild(wordEl);
      item.appendChild(meta);
      historyList.appendChild(item);
      items.push(item);
    });

    if (items.length === 0) {
      historyEmpty.textContent = 'Noch keine beendeten Runden. Deine letzten Lösungen bleiben hier nachschaubar.';
    }
    historyList.hidden = items.length === 0;
    historyEmpty.hidden = items.length > 0;
  }

  function showHistoryError() {
    if (!historyList || !historyEmpty) return;
    historyList.hidden = true;
    historyEmpty.hidden = false;
    historyEmpty.textContent = 'Verlauf konnte nicht geladen werden. Bitte lade die Seite neu.';
  }

  async function loadHistory() {
    if (P.isGuest) return;
    const seq = ++historyRequest;
    try {
      const res = await P.get('/wordle-history.php');
      if (seq !== historyRequest) return;
      if (res && res.ok) renderHistory(res.rounds || []);
      else showHistoryError();
    } catch (e) {
      if (seq === historyRequest) showHistoryError();
    }
  }

  // ---------------------------------------------------------------- Tagesrätsel

  function applyDailyBanner() {
    const banner = $('wd-daily-banner');
    if (banner) banner.hidden = !S.daily;
  }

  async function loadDailyMeta() {
    if (P.isGuest) return;
    const res = await P.get('/daily.php?game_key=wordle');
    if (!res || !res.ok) return;
    const streak = $('wd-daily-streak');
    if (streak) streak.textContent = String((res.streak && res.streak.current) || 0);
    const cd = $('wd-daily-countdown');
    if (cd && Number.isFinite(Number(res.ends_in))) {
      cd.setAttribute('data-ends-in', String(res.ends_in));
    }
  }

  // ---------------------------------------------------------------- Spielablauf

  async function startRun(daily) {
    if (S.busy) return;
    if (P.isGuest) {
      P.toast('Wörtle braucht ein Konto – bitte registriere dich.', 'error');
      return;
    }

    S.busy = true;
    const res = await P.post('/wordle-start.php', { daily: !!daily });
    S.busy = false;

    if (!res || !res.ok) {
      P.toast((res && res.error) || 'Runde konnte nicht gestartet werden.', 'error');
      return;
    }

    S.token = res.token;
    S.daily = !!res.daily;
    S.rows = [];
    S.entry = '';
    S.answer = null;
    S.status = 'active';
    S.busy = false;

    resetKeys();
    renderBoard();
    setKeysEnabled(true);
    updateHud();
    updateControls();
    applyDailyBanner();
    setMessage(S.daily
      ? 'Tagesrätsel: Heute spielen alle dasselbe Wort. Ein Versuch pro Tag.'
      : 'Los geht’s – tippe fünf Buchstaben und drücke Enter.');

    if (S.daily) {
      // Laufenden Tagesversuch fortsetzen: bisherige Versuche vom Server holen,
      // sonst stünde das Feld leer, während der Server sie schon kennt.
      const state = await P.post('/wordle-guess.php', { token: S.token });
      if (state && state.ok) {
        applyState(state);
        if (state.status !== 'active') finishRun(state);
      }
      loadDailyMeta();
    }
  }

  function typeLetter(ch) {
    if (S.status !== 'active' || S.entry.length >= LEN) return;
    S.entry += ch;
    renderBoard();
  }

  function backspace() {
    if (S.status !== 'active' || !S.entry) return;
    S.entry = S.entry.slice(0, -1);
    renderBoard();
  }

  async function submitGuess() {
    if (S.status !== 'active' || S.busy) return;
    if (S.entry.length !== LEN) {
      setMessage('Bitte genau fünf Buchstaben eingeben.');
      return;
    }

    S.busy = true;
    const guess = S.entry;
    const res = await P.post('/wordle-guess.php', { token: S.token, guess: guess });
    S.busy = false;

    if (!res || !res.ok) {
      P.toast((res && res.error) || 'Vermutung konnte nicht geprüft werden.', 'error');
      return;
    }

    S.entry = '';
    applyState(res);

    if (res.status !== 'active') finishRun(res);
  }

  function applyState(res) {
    S.rows = Array.isArray(res.guesses) ? res.guesses : [];
    S.status = res.status || 'active';
    S.answer = res.answer || null;

    S.rows.forEach(function (row) {
      (row.pattern || []).forEach(function (state, i) {
        paintKey(row.word[i], state);
      });
    });

    renderBoard();
    updateHud();
    updateControls();

    if (S.status === 'won') {
      setMessage('Gelöst in ' + S.rows.length + (S.rows.length === 1 ? ' Versuch.' : ' Versuchen.'));
    } else if (S.status === 'lost') {
      setMessage('Leider nicht gelöst.');
    } else {
      const left = MAX - S.rows.length;
      setMessage('Noch ' + left + (left === 1 ? ' Versuch' : ' Versuche') + '.');
    }
  }

  /**
   * Wertung einreichen. Scheitert sie, bleibt das Token erhalten, damit
   * derselbe Versuch erneut gesendet werden kann.
   */
  async function sendScore() {
    if (!S.token) return { awarded: null, tokenKept: false };
    let awarded = null;
    try { awarded = await P.submitResult(S.token, {}); } catch (e) { awarded = null; }
    if (awarded) S.token = null;
    return { awarded: awarded, tokenKept: !awarded && !!S.token };
  }

  async function finishRun(res) {
    setKeysEnabled(false);
    const outcome = await sendScore();
    showResult({ status: res.status, answer: res.answer }, outcome);
    loadHistory();
  }

  async function retrySubmit() {
    if (S.busy || !S.token) return;
    S.busy = true;
    const outcome = await sendScore();
    S.busy = false;
    showResult({ status: S.status, answer: S.answer }, outcome);
    loadHistory();
  }

  /** Fehler, bei denen ein erneuter Wertungsversuch nicht helfen kann. */
  function isFinalSubmitError(message) {
    return /abgelaufen|bereits abgerechnet|nicht serverseitig gestartet|Sitzung nicht gefunden|lässt sich die Runde nicht werten|gehört nicht zur Tages-Challenge/i.test(message);
  }

  function showResult(res, outcome) {
    const awarded = outcome ? outcome.awarded : null;
    const solved = res.status === 'won';
    const attempts = S.rows.length;
    const answer = res.answer ? String(res.answer) : '';
    const subtitle = answer
      ? 'Lösung: ' + answer
      : (solved ? 'Rätsel gelöst.' : 'Leider nicht gelöst.');
    const submitFailed = !!(outcome && outcome.tokenKept);
    const submitError = submitFailed ? String(P.lastSubmitError || '').trim() : '';
    const alreadySettled = submitFailed && /bereits abgerechnet/i.test(submitError);
    const canRetry = submitFailed && !isFinalSubmitError(submitError);
    let note = '';
    if (alreadySettled) {
      note = 'Diese Runde wurde bereits gewertet.';
    } else if (submitFailed) {
      note = 'Die Wertung konnte nicht gespeichert werden.' + (submitError ? ' ' + submitError : '');
    }

    // Enter startet über die Hauptaktion direkt die nächste Runde. Scheiterte
    // die Wertung, wird zuerst das erneute Senden angeboten.
    const actions = [];
    if (canRetry) {
      actions.push({
        label: 'Wertung erneut senden',
        variant: 'primary',
        onClick: retrySubmit,
      });
    }
    actions.push({
      label: S.daily ? 'Frei spielen' : 'Neue Runde',
      variant: canRetry ? 'ghost' : 'primary',
      onClick: function () { startRun(false); },
    });

    Result.show({
      gameKey: 'wordle',
      daily: S.daily,
      dailyRank: true,
      tone: solved ? 'win' : 'loss',
      title: solved
        ? (S.daily ? 'Tagesrätsel gelöst' : 'Rätsel gelöst')
        : 'Leider nicht gelöst',
      // Beim Schnellstart läuft die nächste Runde sofort; der kurze Hinweis
      // muss deshalb das Lösungswort nennen, sonst ist es nirgends sichtbar.
      flashTitle: !solved && answer ? 'Verloren – Lösung: ' + answer.toUpperCase() : '',
      subtitle: subtitle,
      stats: [
        { label: 'Versuche', value: attempts + ' / ' + MAX },
        { label: 'Modus', value: S.daily ? 'Tagesrätsel' : 'Frei' },
      ],
      rewardHtml: Result.rewardHtml(awarded),
      note: note,
      quickStart: !S.daily && (P.isGuest || !!awarded),
      quickStartDelay: 350,
      quickStartReducedDelay: 90,
      actions: actions,
    });
  }

  // ---------------------------------------------------------------- Eingabe

  function handleKey(k) {
    if (k === 'enter') { submitGuess(); return; }
    if (k === 'back') { backspace(); return; }
    if (k && k.length === 1) typeLetter(k);
  }

  document.addEventListener('keydown', function (ev) {
    if (Result.isOpen()) return;
    if (ev.ctrlKey || ev.metaKey || ev.altKey) return;
    const tag = (ev.target && ev.target.tagName ? ev.target.tagName : '').toLowerCase();
    if (tag === 'input' || tag === 'textarea' || tag === 'select') return;

    if (ev.key === 'Enter') { ev.preventDefault(); submitGuess(); return; }
    if (ev.key === 'Backspace') { ev.preventDefault(); backspace(); return; }
    if (/^[a-zA-ZäöüÄÖÜ]$/.test(ev.key)) { ev.preventDefault(); typeLetter(ev.key.toLowerCase()); }
  });

  // ---------------------------------------------------------------- Init

  buildKeys();
  renderBoard();
  updateControls();
  updateHud();

  // Tagesrätsel ist kein Auto-Start: der eine Versuch pro Tag soll bewusst beginnen.
  S.daily = !P.isGuest && new URLSearchParams(location.search).get('daily') === '1';
  applyDailyBanner();
  if (S.daily) {
    loadDailyMeta();
    setMessage('Tagesrätsel bereit – „Runde starten“ beginnt deinen Versuch für heute.');
  }

  $('wd-start').addEventListener('click', function () { startRun(S.daily); });
  $('wd-restart').addEventListener('click', function () { startRun(false); });
  $('wd-daily').addEventListener('click', function () { startRun(true); });
  loadHistory();

  // Automatikmodus gilt nur für die freie Runde. Das Tagesrätsel bleibt
  // bewusst beim Start-Button, damit der eine Versuch nicht verloren geht.
  if (P.autostart === true && !S.daily) startRun(false);
})();
