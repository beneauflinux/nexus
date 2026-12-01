/**
 * MEMORY – Nexus Arcade
 * ============================================================
 * Klassisches Memory mit drei Kartensets und drei Schwierigkeitsgraden.
 * Vanilla JS (ES2020) · nutzt die Plattform-API (window.Platform) für
 * Sessions, Punktevergabe, Toasts und Zeitformatierung.
 *
 * Einstieg: DOMContentLoaded + Prüfung auf .gp-memory (siehe init()).
 */
(function () {
  'use strict';

  /* ------------------------------------------------------------ Konfiguration */

  // Kartensets: je 18 Symbole. Die geforderten 12 sind enthalten,
  // 6 zusätzliche stellen sicher, dass "Schwer" (18 Paare) ausschließlich
  // echte Paare (jedes Symbol genau 2×) enthält.
  const SETS = {
    animals: {
      label: 'Tiere',
      icon: '🐱',
      symbols: ['🐱', '🐶', '🦊', '🐼', '🦁', '🐸', '🐵', '🦉', '🐷', '🐨', '🦄', '🐢', '🐰', '🦋', '🐙', '🦖', '🐝', '🦜'],
    },
    space: {
      label: 'Weltraum',
      icon: '🚀',
      symbols: ['🚀', '🪐', '⭐', '🌙', '☄️', '🛸', '🌍', '🔭', '🌠', '🌌', '☀️', '🛰️', '🌚', '🌝', '💫', '⚡', '🔮', '🌞'],
    },
    food: {
      label: 'Essen',
      icon: '🍕',
      symbols: ['🍕', '🍔', '🌮', '🍩', '🍓', '🧁', '🍎', '🍇', '🥑', '🍟', '🍿', '🧀', '🌭', '🥨', '🍪', '🍫', '🍬', '🍉'],
    },
  };

  // Schwierigkeitsgrade: Grid-Maße + Paaranzahl
  const DIFFS = {
    easy:   { label: 'Leicht', cols: 4, rows: 4, pairs: 8 },
    medium: { label: 'Mittel', cols: 6, rows: 4, pairs: 12 },
    hard:   { label: 'Schwer', cols: 6, rows: 6, pairs: 18 },
  };

  const GAME_KEY = 'memory';
  const REVEAL_MS = 750; // Dauer, die ein falsches Paar offen bleibt

  /* ------------------------------------------------------------ Plattform */

  // Defensiver Fallback, falls platform.js nicht geladen wurde:
  // das Spiel bleibt so immer spielbar (ungewertet).
  const P = window.Platform || {
    isGuest: true,
    startSession: async () => null,
    submitResult: async () => null,
    toast: () => {},
    formatTime: (s) => {
      s = Math.max(0, Math.floor(s));
      const m = Math.floor(s / 60), ss = String(s % 60).padStart(2, '0');
      return m + ':' + ss;
    },
  };

  /* ------------------------------------------------------------ Spielzustand */

  const settings = { set: 'animals', diff: 'easy' };

  let deck = [];        // gemischte Symbole (jedes 2×)
  let first = null;     // zuerst aufgedeckte Karte
  let second = null;    // zweite Karte des Zugs
  let lock = false;     // Eingaben gesperrt (z. B. während des Zurückdrehens)
  let matched = 0;      // gefundene Paare
  let moves = 0;        // Züge (jedes Aufdecken eines Kartenpaars = 1 Zug)
  let pairs = DIFFS.easy.pairs;
  let running = false;  // läuft gerade eine Runde?
  let token = null;     // Session-Token der aktuellen gewerteten Runde
  let seed = 0;         // Seed der Runde (Server-Replay)
  let rng = null;       // mulberry32 für das Deck
  let reveals = [];     // Aufdeck-Reihenfolge (Kartenindizes)

  // Timer (startet beim ersten Aufdecken)
  let timerId = null;
  let startTs = null;
  let elapsed = 0;

  // Timeout fürs Zurückdrehen (damit ein Reset ihn abbrechen kann)
  let mismatchTimer = null;

  /* ------------------------------------------------------------ DOM */

  let el = {}; // Referenzen, werden in init() befüllt

  /* ------------------------------------------------------------ Einstieg */

  document.addEventListener('DOMContentLoaded', init);

  function init() {
    // Nur starten, wenn das Spiel-Markup vorhanden ist
    const root = document.querySelector('.gp-memory');
    if (!root) return;

    el = {
      setup:      document.getElementById('gpMemSetup'),
      game:       document.getElementById('gpMemGame'),
      grid:       document.getElementById('gpMemGrid'),
      setChips:   document.getElementById('gpSetChips'),
      diffChips:  document.getElementById('gpDiffChips'),
      startBtn:   document.getElementById('gpStartBtn'),
      setupHint:  document.getElementById('gpSetupHint'),
      setupInfo:  document.getElementById('gpSetupInfo'),
      changeBtn:  document.getElementById('gpChangeSettings'),
      hudTime:    document.getElementById('gpHudTime'),
      hudMoves:   document.getElementById('gpHudMoves'),
      hudPairs:   document.getElementById('gpHudPairs'),
      hudPairFill: document.getElementById('gpHudPairFill'),
      hudMode:    document.getElementById('gpHudMode'),
      overlay:    document.getElementById('gpMemOverlay'),
      winTime:    document.getElementById('gpWinTime'),
      winMoves:   document.getElementById('gpWinMoves'),
      winPairs:   document.getElementById('gpWinPairs'),
      winReward:  document.getElementById('gpWinReward'),
      winPoints:  document.getElementById('gpWinPoints'),
      winBadges:  document.getElementById('gpWinBadges'),
      winNote:    document.getElementById('gpWinNote'),
      playAgain:  document.getElementById('gpPlayAgain'),
      backToSetup: document.getElementById('gpBackToSetup'),
    };
    if (!el.grid || !el.setup || !el.game) return;

    renderSetupHint();

    // Setup-Chips: Event-Delegation (Kartenset)
    el.setChips.addEventListener('click', (e) => {
      const chip = e.target.closest('.gp-chip');
      if (!chip || !SETS[chip.dataset.set]) return;
      settings.set = chip.dataset.set;
      selectChip(el.setChips, chip);
    });

    // Setup-Chips: Event-Delegation (Schwierigkeit)
    el.diffChips.addEventListener('click', (e) => {
      const chip = e.target.closest('.gp-chip');
      if (!chip || !DIFFS[chip.dataset.diff]) return;
      settings.diff = chip.dataset.diff;
      selectChip(el.diffChips, chip);
      renderSetupInfo();
    });

    // Buttons
    el.startBtn.addEventListener('click', startRound);
    el.changeBtn.addEventListener('click', abortToSetup);
    el.playAgain.addEventListener('click', startRound);
    el.backToSetup.addEventListener('click', abortToSetup);
  }

  /** Aktiven Chip innerhalb einer Chip-Gruppe markieren. */
  function selectChip(container, chip) {
    container.querySelectorAll('.gp-chip').forEach((c) => c.classList.toggle('is-active', c === chip));
  }

  /** Hinweis unter dem Start-Button je nach Login-Status. */
  function renderSetupHint() {
    el.setupHint.textContent = P.isGuest
      ? 'Hinweis: Als Gast läuft diese Runde ungewertet.'
      : 'Eingeloggt – die Runde wird gewertet (Punkte, XP & Rekord).';
    renderSetupInfo();
  }

  /** Infozeile: wie viele Karten und Paare die gewählte Stufe hat. */
  function renderSetupInfo() {
    if (!el.setupInfo) return;
    const diff = DIFFS[settings.diff];
    el.setupInfo.textContent = diff.cols * diff.rows + ' Karten · ' + diff.pairs + ' Paare';
  }

  /* ------------------------------------------------------------ Runde starten / abbrechen */

  /** Startet eine neue Runde mit den gewählten Einstellungen (neu gemischt). */
  async function startRound() {
    pairs = DIFFS[settings.diff].pairs;

    // Interne Zustände & Timer komplett auf Anfang
    resetRoundState();

    // Seed fürs Deck: der Server mischt mit demselben RNG nach.
    seed = randomSeed();
    rng = createRng(seed);

    // Spielfeld aufbauen und anzeigen
    deck = buildDeck();
    renderGrid();
    updateHud();

    el.overlay.classList.remove('show');
    el.overlay.hidden = true;
    el.setup.hidden = true;
    el.game.hidden = false;
    running = true;

    // Session-Token holen – nur für eingeloggte Nutzer.
    // Bei null (Gast/Fehler) wird ungewertet gespielt.
    lock = true; // Eingaben sperren, bis die Session geklärt ist
    token = P.isGuest ? null : await P.startSession(GAME_KEY, settings.diff);
    lock = false;
  }

  /** Runde verwerfen und zurück zum Setup. */
  function abortToSetup() {
    resetRoundState();
    el.overlay.classList.remove('show');
    el.overlay.hidden = true;
    el.game.hidden = true;
    el.setup.hidden = false;
  }

  /** Interne Zustände & Timer komplett zurücksetzen. */
  function resetRoundState() {
    stopTimer();
    if (mismatchTimer) { clearTimeout(mismatchTimer); mismatchTimer = null; }
    first = null;
    second = null;
    lock = false;
    matched = 0;
    moves = 0;
    elapsed = 0;
    token = null;
    running = false;
    seed = 0;
    rng = null;
    reveals = [];
  }

  /* ------------------------------------------------------------ Deck & Rendern */

  /** Fisher-Yates-Mischung mit dem Seed-RNG (Server spielt identisch nach). */
  function shuffle(arr) {
    for (let i = arr.length - 1; i > 0; i--) {
      const j = Math.floor(rng() * (i + 1));
      [arr[i], arr[j]] = [arr[j], arr[i]];
    }
    return arr;
  }

  /** Zufälliger 32-Bit-Seed für die Runde. */
  function randomSeed() {
    try {
      const buf = new Uint32Array(1);
      crypto.getRandomValues(buf);
      return buf[0] >>> 0;
    } catch (e) {
      return (Math.random() * 4294967296) >>> 0;
    }
  }

  /** mulberry32 – bit-identisch zu rng2048_next() in includes/game2048.php. */
  function createRng(state) {
    let a = state | 0;
    return function () {
      a = (a + 0x6D2B79F5) | 0;
      let t = Math.imul(a ^ (a >>> 15), 1 | a);
      t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
      return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
  }

  /**
   * Baut ein neues Deck: `pairs` zufällige Symbole aus dem Kartenset,
   * jedes Symbol genau zweimal (echte Paare), anschließend gemischt.
   */
  function buildDeck() {
    const symbols = shuffle([...SETS[settings.set].symbols]).slice(0, pairs);
    return shuffle(symbols.flatMap((s) => [s, s]));
  }

  /** Rendert alle Karten ins Grid. */
  function renderGrid() {
    const diff = DIFFS[settings.diff];
    el.grid.innerHTML = '';
    el.grid.dataset.cols = String(diff.cols); // steuert Spaltenzahl via CSS
    el.grid.dataset.rows = String(diff.rows); // unterscheidet 6×4 von 6×6

    const frag = document.createDocumentFragment();
    deck.forEach((sym, i) => {
      const card = document.createElement('button');
      card.type = 'button';
      card.className = 'gp-card';
      card.dataset.sym = sym;
      card.setAttribute('aria-label', 'Verdeckte Karte ' + (i + 1));

      const inner = document.createElement('span');
      inner.className = 'gp-card-inner';

      // Rückseite: einheitliches Netz-Logo
      const back = document.createElement('span');
      back.className = 'gp-card-face gp-card-back';
      back.setAttribute('aria-hidden', 'true');
      const logo = document.createElement('span');
      logo.className = 'gp-card-logo';
      logo.textContent = 'N';
      back.appendChild(logo);

      // Vorderseite: Symbol
      const front = document.createElement('span');
      front.className = 'gp-card-face gp-card-front';
      front.setAttribute('aria-hidden', 'true');
      front.textContent = sym;

      inner.appendChild(back);
      inner.appendChild(front);
      card.appendChild(inner);
      card.addEventListener('click', () => onCardClick(card, i));
      frag.appendChild(card);
    });
    el.grid.appendChild(frag);
  }

  /* ------------------------------------------------------------ Spiel-Logik */

  /**
   * Klick/Touch auf eine Karte:
   * - max. 2 Karten gleichzeitig offen
   * - Paar → bleibt offen (grüner Puls via CSS)
   * - kein Paar → nach REVEAL_MS zurückdrehen, Eingaben bis dahin gesperrt
   */
  function onCardClick(card, idx) {
    if (!running || lock) return;
    if (card === first || card.classList.contains('flipped') || card.classList.contains('matched')) return;

    // Karte aufdecken (Index für das Server-Replay protokollieren)
    card.classList.add('flipped');
    if (idx >= 0) reveals.push(idx);
    card.setAttribute('aria-label', 'Karte ' + card.dataset.sym);

    // Timer startet beim ersten Aufdecken der Runde
    if (!startTs) startTimer();

    if (!first) {
      first = card; // erste Karte des Zugs
      return;
    }

    // Zweite Karte → der Zug ist komplett
    second = card;
    moves++;
    updateHud();
    lock = true;

    if (first.dataset.sym === second.dataset.sym) {
      // Paar gefunden: offen lassen und grün markieren
      first.classList.add('matched');
      second.classList.add('matched');
      first.setAttribute('aria-label', 'Gefundenes Paar ' + first.dataset.sym);
      second.setAttribute('aria-label', 'Gefundenes Paar ' + second.dataset.sym);
      matched++;
      updateHud();
      first = null;
      second = null;
      lock = false;

      if (matched === pairs) finish(); // alle Paare → Sieg
    } else {
      // Kein Paar: kurz wackeln, nach der Reveal-Zeit zurückdrehen
      first.classList.add('is-wrong');
      second.classList.add('is-wrong');
      mismatchTimer = setTimeout(() => {
        [first, second].forEach((c) => {
          if (!c) return;
          c.classList.remove('flipped', 'is-wrong');
          c.setAttribute('aria-label', 'Verdeckte Karte');
        });
        first = null;
        second = null;
        lock = false;
      }, REVEAL_MS);
    }
  }

  /* ------------------------------------------------------------ Timer */

  /** Startet die Zeitmessung (beim ersten Aufdecken). */
  function startTimer() {
    startTs = Date.now();
    timerId = setInterval(() => {
      elapsed = Math.floor((Date.now() - startTs) / 1000);
      el.hudTime.textContent = P.formatTime(elapsed);
    }, 500);
  }

  /** Stoppt die Zeitmessung und schreibt den Endstand ins HUD. */
  function stopTimer() {
    if (timerId) { clearInterval(timerId); timerId = null; }
    if (startTs) elapsed = Math.floor((Date.now() - startTs) / 1000);
    startTs = null;
    if (el.hudTime) el.hudTime.textContent = P.formatTime(elapsed);
  }

  /* ------------------------------------------------------------ HUD */

  /** Aktualisiert Zug-, Paar- und Modus-Anzeige. */
  function updateHud() {
    const set = SETS[settings.set];
    const diff = DIFFS[settings.diff];
    el.hudMoves.textContent = String(moves);
    el.hudPairs.textContent = matched + '/' + pairs;
    if (el.hudPairFill) {
      el.hudPairFill.style.width = (pairs > 0 ? Math.round((matched / pairs) * 100) : 0) + '%';
    }

    // Modus: ausführlich in der Seitenspalte, kurz in der einzeiligen HUD-Leiste.
    const modeFull = set.icon + ' ' + set.label + ' · ' + diff.label;
    const modeShort = diff.label;
    const full = el.hudMode.querySelector('.gp-mode-full');
    const short = el.hudMode.querySelector('.gp-mode-short');
    if (full && short) {
      full.textContent = modeFull;
      short.textContent = modeShort;
      el.hudMode.title = modeFull;
    } else {
      el.hudMode.textContent = modeFull;
    }
  }

  /* ------------------------------------------------------------ Sieg & Ergebnis */

  /**
   * Runde gelöst: Timer stoppen, Ergebnis GENAU EINMAL einreichen
   * (falls ein Token existiert) und das Ergebnis-Overlay zeigen.
   */
  async function finish() {
    if (!running) return;
    running = false;
    stopTimer();

    let awarded = null;
    let hadToken = false;
    if (token) {
      hadToken = true;
      const current = token;
      token = null; // Token danach verwerfen
      // Server spielt Deck (Seed) und Aufdeckfolge selbst nach.
      awarded = await P.submitResult(current, {
        seed: seed,
        set: settings.set,
        reveals: reveals.slice(),
      });
    }

    showWinOverlay(awarded, hadToken);
  }

  /** Befüllt und öffnet das Ergebnis-Overlay. */
  function showWinOverlay(awarded, hadToken) {
    el.winTime.textContent = P.formatTime(elapsed);
    el.winMoves.textContent = String(moves);
    el.winPairs.textContent = matched + '/' + pairs;

    // Belohnungsbereich: nur bei erfolgreich gewerteter Runde
    el.winReward.hidden = !awarded;
    el.winBadges.innerHTML = '';
    if (awarded) {
      el.winPoints.textContent = '+' + awarded.points + ' Punkte · +' + awarded.xp + ' XP';

      const badges = [];
      if (awarded.level_up) badges.push({ cls: 'gp-badge-accent', text: '⭐ Level ' + awarded.level });
      if (awarded.personal_best) badges.push({ cls: 'gp-badge-success', text: '🏆 Neuer Rekord' });
      (awarded.achievements || []).forEach((a) => {
        badges.push({ cls: 'gp-badge-accent', text: (a.icon ? a.icon + ' ' : '') + a.name });
      });
      badges.forEach((b) => {
        const span = document.createElement('span');
        span.className = 'gp-win-badge ' + b.cls;
        span.textContent = b.text;
        el.winBadges.appendChild(span);
      });

      el.winNote.textContent = 'Ergebnis wurde gespeichert.';
    } else if (hadToken) {
      el.winNote.textContent = 'Punkte konnten leider nicht gespeichert werden.';
    } else {
      el.winNote.textContent = P.isGuest
        ? 'Gastmodus: Ergebnisse werden nicht gespeichert.'
        : 'Ungewertete Runde – keine Punkte vergeben.';
    }

    // Overlay einblenden
    el.overlay.hidden = false;
    requestAnimationFrame(() => el.overlay.classList.add('show'));
    el.playAgain.focus();
  }
})();
