/**
 * NEXUS Arcade – Sudoku
 * Vollständige Spiellogik: Generator mit eindeutiger Lösung, Notizen, Hinweise,
 * Timer, Pause, Auto-Speichern (Plattform-API) und gemeinsamen Result-Hub.
 */
(function () {
    'use strict';

    const root = document.querySelector('.gp-sudoku');
    if (!root) return;

    const GAME_KEY = 'sudoku';
    const $ = (id) => document.getElementById(id);
    const P = window.Platform;
    const Result = window.GameResult;
    // Tages-Challenge: gleiches Rätsel für alle, ein Versuch pro Tag.
    const DAILY = !P.isGuest && new URLSearchParams(location.search).get('daily') === '1';

    // ------------------------------------------------------------- Konstanten
    const TARGETS = { easy: 38, medium: 32, hard: 28, boss: 24 };   // Ziel-Anzahl Vorgaben
    const MIN_GIVENS = 22;

    // ------------------------------------------------------------- Zustand
    const S = {
        diff: 'easy',
        board: new Array(81).fill(0),   // aktueller Stand (0 = leer)
        given: new Array(81).fill(false),
        solution: new Array(81).fill(0),
        notes: new Array(81).fill(0),   // Bitmaske: Bit d-1 = Notiz d
        sel: -1,
        noteMode: false,
        time: 0,
        running: false,                 // Timer-Tick aktiv
        paused: false,
        finished: false,
        errors: 0,
        hintsUsed: 0,
        paidHints: 0,
        hintMarks: 0,
        hintPending: false,
        token: null,
        loaded: false,
    };

    let timerId = null;
    let saveTimerId = null;
    // Tages-Challenge: laufender Versuch, dessen Fortschritt beim Start
    // übernommen wird (Token-Abgleich passiert in newGame).
    let pendingResume = null;

    // ============================================================= GENERATOR

    /** Kandidaten für eine Zelle (Zeile/Spalte/Block beachten) */
    function candidates(board, idx) {
        const r = Math.floor(idx / 9), c = idx % 9;
        const used = new Set();
        for (let i = 0; i < 9; i++) {
            used.add(board[r * 9 + i]);
            used.add(board[i * 9 + c]);
        }
        const br = Math.floor(r / 3) * 3, bc = Math.floor(c / 3) * 3;
        for (let i = 0; i < 3; i++)
            for (let j = 0; j < 3; j++)
                used.add(board[(br + i) * 9 + bc + j]);
        const out = [];
        for (let d = 1; d <= 9; d++) if (!used.has(d)) out.push(d);
        return out;
    }

    /** Füllt das Gitter per Backtracking mit zufälliger Kandidatenreihenfolge. */
    function fillGrid(board) {
        const idx = board.indexOf(0);
        if (idx === -1) return true;
        const cands = candidates(board, idx);
        for (let i = cands.length - 1; i > 0; i--) {          // Fisher-Yates
            const j = Math.floor(Math.random() * (i + 1));
            [cands[i], cands[j]] = [cands[j], cands[i]];
        }
        for (const d of cands) {
            board[idx] = d;
            if (fillGrid(board)) return true;
            board[idx] = 0;
        }
        return false;
    }

    /** Zählt Lösungen (Abbruch bei Limit) – für Eindeutigkeitsprüfung. */
    function countSolutions(board, limit) {
        let count = 0;
        const idx = board.indexOf(0);
        if (idx === -1) return 1;
        const cands = candidates(board, idx);
        for (const d of cands) {
            board[idx] = d;
            count += countSolutions(board, limit - count);
            board[idx] = 0;
            if (count >= limit) return count;
        }
        return count;
    }

    /** Erzeugt Rätsel mit eindeutiger Lösung. */
    function generate(diff) {
        const solution = new Array(81).fill(0);
        fillGrid(solution);

        const board = solution.slice();
        const positions = [];
        for (let i = 0; i < 81; i++) positions.push(i);
        for (let i = positions.length - 1; i > 0; i--) {
            const j = Math.floor(Math.random() * (i + 1));
            [positions[i], positions[j]] = [positions[j], positions[i]];
        }

        let givens = 81;
        const target = Math.max(TARGETS[diff] || 32, MIN_GIVENS);
        for (const pos of positions) {
            if (givens <= target) break;
            const backup = board[pos];
            board[pos] = 0;
            if (countSolutions(board, 2) !== 1) board[pos] = backup;
            else givens--;
        }
        return { board, solution };
    }

    /** Serverseitiges Rätsel der Session laden (nur Vorgaben, ohne Lösung). */
    async function loadServerPuzzle(token) {
        try {
            return await P.post('/sudoku-puzzle.php', { token: token });
        } catch (e) {
            return null;
        }
    }

    /** Lösung zu den Vorgaben finden (das Server-Rätsel ist eindeutig). */
    function solvePuzzle(puzzle) {
        const grid = puzzle.slice();
        if (!fillGrid(grid)) return new Array(81).fill(0);
        return grid;
    }

    // ============================================================= UI-AUFBAU

    const boardEl = $('board');
    const cells = [];
    const padBtns = [];   // padBtns[1..9] = Taste der Ziffer

    function buildBoard() {
        boardEl.innerHTML = '';
        for (let i = 0; i < 81; i++) {
            const cell = document.createElement('div');
            cell.className = 'gp-cell';
            cell.dataset.i = i;
            cell.addEventListener('click', () => selectCell(i));
            boardEl.appendChild(cell);
            cells.push(cell);
        }
    }

    function render() {
        for (let i = 0; i < 81; i++) {
            const cell = cells[i];
            const v = S.board[i];
            const r = Math.floor(i / 9), c = i % 9;

            cell.classList.toggle('given', S.given[i]);
            // Selbst gesetzt und richtig: gesperrt und als korrekt markiert
            cell.classList.toggle('correct', !S.given[i] && v !== 0 && v === S.solution[i]);
            cell.classList.toggle('selected', i === S.sel);
            cell.classList.toggle('wrong', !S.given[i] && v !== 0 && v !== S.solution[i]);
            cell.classList.toggle('peer', S.sel >= 0 && i !== S.sel &&
                (r === Math.floor(S.sel / 9) || c === (S.sel % 9) || sameBox(i, S.sel)));
            cell.classList.toggle('same', S.sel >= 0 && v !== 0 && v === S.board[S.sel]);

            // Inhalt: Wert oder Notizen
            if (v !== 0) {
                cell.textContent = v;
            } else {
                cell.textContent = '';
                if (S.notes[i] !== 0) {
                    const notes = document.createElement('div');
                    notes.className = 'gp-notes';
                    for (let d = 1; d <= 9; d++) {
                        const span = document.createElement('span');
                        span.textContent = (S.notes[i] & (1 << (d - 1))) ? d : '';
                        notes.appendChild(span);
                    }
                    cell.appendChild(notes);
                }
            }
        }
        $('hud-time').textContent = P.formatTime(S.time);
        $('hud-errors').textContent = S.errors;
        const freeHints = Math.max(0, 3 - S.hintsUsed);
        $('hud-hints').textContent = freeHints;
        $('btn-hint').disabled = S.finished || S.hintPending;
        $('btn-hint').innerHTML = freeHints > 0
            ? '<span>Hinweis (<span id="hint-left">' + freeHints + '</span>)</span>'
            : (S.hintMarks > 0 ? 'Tipp (' + S.hintMarks + ')' : 'Tipp kaufen');
        // Während ein Hinweis läuft, darf keine neue Runde den Request überholen.
        document.querySelectorAll('#diff-picker .diff-btn').forEach(b => {
            b.disabled = S.hintPending;
        });
        const newGameBtn = $('btn-new');
        if (newGameBtn) newGameBtn.disabled = S.hintPending;
        renderPad();
    }

    /** Eindeutige ID für einen Hinweis-Request (idempotenter Retry). */
    function newHintRequestId() {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
            return window.crypto.randomUUID();
        }
        return 'hint-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10);
    }

    /** Serverseitige Hinweis-Zähler in den UI-Zustand übernehmen. */
    function applyServerHintMeta(meta) {
        if (!meta) return;
        if (meta.free_hints_used !== undefined) {
            const used = Number(meta.free_hints_used);
            if (!Number.isNaN(used)) S.hintsUsed = Math.max(0, Math.min(3, used));
        }
        if (meta.paid_hints !== undefined) {
            const paid = Number(meta.paid_hints);
            if (!Number.isNaN(paid)) S.paidHints = Math.max(0, paid);
        }
        if (meta.hints_left !== undefined) {
            const marks = Number(meta.hints_left);
            if (!Number.isNaN(marks)) S.hintMarks = Math.max(0, marks);
        }
    }

    /** Wie oft eine Ziffer bereits RICHTIG steht (Vorgaben zählen mit). */
    function digitDoneCount(d) {
        let n = 0;
        for (let i = 0; i < 81; i++) {
            if (S.board[i] === d && S.board[i] === S.solution[i]) n++;
        }
        return n;
    }

    /**
     * Pad-Zähler: zeigt je Ziffer, wie viele noch fehlen, und blendet die Taste
     * aus, sobald alle neun richtig stehen. Gezählt werden bewusst nur richtige
     * Zellen – eine falsche Eingabe darf die Ziffer nicht vorzeitig abschließen.
     */
    function renderPad() {
        for (let d = 1; d <= 9; d++) {
            const btn = padBtns[d];
            if (!btn) continue;
            const left = Math.max(0, 9 - digitDoneCount(d));
            const chip = btn.querySelector('.gp-num-left');
            if (chip) chip.textContent = String(left);
            const finished = left === 0;
            btn.classList.toggle('is-done', finished);
            btn.disabled = finished;
            btn.setAttribute('aria-hidden', finished ? 'true' : 'false');
        }
    }

    function sameBox(a, b) {
        return Math.floor(a / 27) === Math.floor(b / 27) &&
            Math.floor((a % 9) / 3) === Math.floor((b % 9) / 3);
    }

    // ============================================================= AKTIONEN

    function selectCell(i) {
        if (S.finished || S.paused || S.hintPending) return;
        S.sel = i;
        render();
    }

    function inputDigit(d) {
        if (S.finished || S.paused || S.hintPending || S.sel < 0) return;
        const i = S.sel;
        if (S.given[i]) return;
        // Richtig gesetzte Zahlen sind gesperrt (nicht überschreibbar/löschbar)
        if (S.board[i] === S.solution[i]) return;
        // Sind alle neun richtig platziert, nimmt das Pad die Ziffer nicht mehr an
        if (d > 0 && digitDoneCount(d) >= 9) return;
        startTimer();

        if (d === 0) {                                   // löschen
            S.board[i] = 0;
            S.notes[i] = 0;
        } else if (S.noteMode && S.board[i] === 0) {     // Notiz setzen/entfernen
            S.notes[i] ^= (1 << (d - 1));
        } else {                                         // echter Wert
            const prev = S.board[i];
            S.board[i] = d;
            S.notes[i] = 0;
            if (d !== S.solution[i]) {
                if (prev !== d) { S.errors++; }
            } else {
                removeNoteFromPeers(i, d);
                if (isSolved()) { win(); return; }
            }
        }
        scheduleSave();
        render();
    }

    function removeNoteFromPeers(idx, d) {
        const r = Math.floor(idx / 9), c = idx % 9;
        const br = Math.floor(r / 3) * 3, bc = Math.floor(c / 3) * 3;
        for (let k = 0; k < 81; k++) {
            if (k === idx) continue;
            const kr = Math.floor(k / 9), kc = k % 9;
            if (kr === r || kc === c || (Math.floor(kr / 3) === br / 3 && Math.floor(kc / 3) === bc / 3)) {
                S.notes[k] &= ~(1 << (d - 1));
            }
        }
    }

    function isSolved() {
        for (let i = 0; i < 81; i++) {
            if (S.board[i] !== S.solution[i]) return false;
        }
        return true;
    }

    async function useHint() {
        if (S.finished || S.paused || S.hintPending) return;

        let idx = -1;
        let value = 0;
        const sessionToken = S.token;

        // Gäste haben keinen Serverzustand; ihre drei Hinweise bleiben lokal.
        if (P.isGuest) {
            const freeHints = Math.max(0, 3 - S.hintsUsed);
            if (freeHints <= 0) {
                P.toast('Keine Tipp-Marken – kaufe Tipps im Punkte-Shop.', 'error');
                return;
            }
            idx = S.sel;
            if (idx < 0 || S.given[idx] || S.board[idx] === S.solution[idx]) {
                idx = -1;
                for (let i = 0; i < 81; i++) {
                    if (!S.given[i] && S.board[i] !== S.solution[i]) { idx = i; break; }
                }
            }
            if (idx === -1) return;
            value = S.solution[idx];
            S.hintsUsed++;
            P.toast('Hinweis eingesetzt (' + (3 - S.hintsUsed) + ' übrig)', 'info');

            S.board[idx] = value;
            S.notes[idx] = 0;
            S.sel = idx;
            removeNoteFromPeers(idx, value);
            scheduleSave();
            render();
            if (isSolved()) win();
            return;
        }

        if (!S.token) {
            P.toast('Rätsel ist nicht serverseitig verbunden – bitte starte ein neues.', 'error');
            return;
        }

        // Angemeldet: Freie und bezahlte Hinweise zählt ausschließlich der Server.
        if (S.hintPending) return;
        S.hintPending = true;
        render();
        const requestId = newHintRequestId();
        const payload = {
            token: S.token,
            cell: S.sel,
            board: S.board.slice(),
            request_id: requestId,
        };
        let res;
        try {
            try {
                res = await P.post('/sudoku-hint.php', payload);
            } catch (firstError) {
                // Ein Retry mit derselben ID ist nach einem verlorenen Commit sicher.
                res = await P.post('/sudoku-hint.php', payload);
            }
            // Falls die Runde trotz deaktivierter Buttons gewechselt wurde:
            // niemals eine Antwort auf ein anderes Rätsel anwenden.
            if (S.token !== sessionToken || S.finished) return;
            if (!res || !res.ok) {
                if (res && /keine tipp-marken/i.test(String(res.error || ''))) {
                    window.location.href = P.url('shop.php?tab=hints');
                    return;
                }
                P.toast((res && res.error) || 'Tipp nicht verfügbar.', 'error');
                return;
            }
            idx = parseInt(res.cell, 10);
            value = parseInt(res.value, 10);
            if (!Number.isInteger(idx) || !Number.isInteger(value)) {
                P.toast('Ungültige Tipp-Antwort.', 'error');
                return;
            }

            applyServerHintMeta(res);
            if (res.paid) {
                P.toast('Tipp eingesetzt · ' + S.hintMarks + ' Marken übrig', 'info');
            } else {
                P.toast('Hinweis eingesetzt (' + Math.max(0, 3 - S.hintsUsed) + ' übrig)', 'info');
            }
        } catch (e) {
            P.toast('Tipp nicht verfügbar. Bitte versuche es erneut.', 'error');
            return;
        } finally {
            S.hintPending = false;
            render();
        }

        S.board[idx] = value;
        S.notes[idx] = 0;
        S.sel = idx;
        removeNoteFromPeers(idx, value);
        scheduleSave();
        render();
        if (isSolved()) win();
    }

    // ============================================================= TIMER / PAUSE

    function startTimer() {
        if (S.running || S.finished) return;
        S.running = true;
        timerId = setInterval(() => {
            if (S.paused || S.finished) return;
            S.time++;
            $('hud-time').textContent = P.formatTime(S.time);
        }, 1000);
    }

    function stopTimer() {
        S.running = false;
        if (timerId) { clearInterval(timerId); timerId = null; }
    }

    function setPaused(p) {
        if (S.finished) return;
        S.paused = p;
        $('pause-overlay').hidden = !p;
        $('btn-pause').textContent = p ? 'Weiter' : 'Pause';
        render();
    }

    document.addEventListener('visibilitychange', () => {
        if (document.hidden && !S.paused && !S.finished && S.loaded) {
            setPaused(true);
            saveNow();
        }
    });

    // ============================================================= SPEICHERN

    function snapshot() {
        return {
            difficulty: S.diff,
            board: S.board.slice(),
            given: S.given.slice(),
            solution: S.solution.slice(),
            notes: S.notes.slice(),
            time: S.time,
            errors: S.errors,
            hintsUsed: S.hintsUsed,
            paidHints: S.paidHints,
            token: S.token,
        };
    }

    function scheduleSave() {
        if (saveTimerId) return;
        saveTimerId = setTimeout(() => { saveTimerId = null; saveNow(); }, 800);
    }

    function saveNow() {
        if (S.finished) return;
        Platform_save(snapshot());
    }

    function Platform_save(state) {
        P.saveGame(GAME_KEY, state).catch(() => {});
    }

    function restoreState(state) {
        S.diff = ['easy', 'medium', 'hard', 'boss'].includes(state.difficulty) ? state.difficulty : 'easy';
        S.board = state.board.slice();
        S.given = state.given.slice();
        S.solution = state.solution.slice();
        S.notes = (state.notes || []).slice();
        while (S.notes.length < 81) S.notes.push(0);
        S.time = Math.max(0, state.time | 0);
        S.errors = Math.max(0, state.errors | 0);
        S.hintsUsed = Math.max(0, Math.min(3, state.hintsUsed | 0));
        S.paidHints = Math.max(0, state.paidHints | 0);
        S.token = typeof state.token === 'string' ? state.token : null;
        S.sel = -1;
    }

    // ============================================================= SPIELFLUSS

    async function newGame(diff, skipConfirm) {
        if (S.hintPending) return;
        const inProgress = !S.finished && S.board.some((v, i) => !S.given[i] && v !== 0);
        if (!skipConfirm && inProgress) {
            const go = await P.confirm('Neues Rätsel starten? Dein aktueller Fortschritt geht verloren.', {
                title: 'Neues Rätsel', okLabel: 'Neu starten', danger: true,
            });
            if (!go) return;
        }

        if (P.hideStartGate) P.hideStartGate();
        S.diff = diff;
        S.finished = false;
        S.paused = false;
        S.errors = 0;
        S.hintsUsed = 0;
        S.paidHints = 0;
        S.time = 0;
        S.sel = -1;
        S.token = null;

        document.querySelectorAll('#diff-picker .diff-btn').forEach(b =>
            b.classList.toggle('active', b.dataset.diff === diff));

        stopTimer();
        Result.hide();
        $('pause-overlay').hidden = true;
        $('btn-pause').textContent = 'Pause';

        // Angemeldet: Rätsel kommt vom Server (eindeutige Lösung), damit die
        // Lösung serverseitig geprüft werden kann. Gäste spielen lokal.
        let puzzle = null;
        let solution = null;
        let serverHintMeta = null;
        if (!P.isGuest) {
            const token = await P.startSession(GAME_KEY, diff, DAILY ? { daily: true } : null);
            if (token) {
                const res = await loadServerPuzzle(token);
                if (res && res.ok && Array.isArray(res.puzzle) && res.puzzle.length === 81) {
                    S.token = token;
                    puzzle = res.puzzle.map(v => parseInt(v, 10) || 0);
                    solution = solvePuzzle(puzzle);
                    serverHintMeta = res;
                    // Beim Tagesrätsel gibt der Server die Stufe vor.
                    if (DAILY && ['easy', 'medium', 'hard'].includes(res.difficulty)) {
                        S.diff = res.difficulty;
                        document.querySelectorAll('#diff-picker .diff-btn').forEach(b =>
                            b.classList.toggle('active', b.dataset.diff === S.diff));
                    }
                }
            }
        }

        if (!puzzle) {
            const gen = generate(diff);
            puzzle = gen.board;
            solution = gen.solution;
            if (!P.isGuest) {
                P.toast(DAILY && P.lastSessionError
                    ? P.lastSessionError
                    : 'Rätsel konnte nicht geladen werden – Runde wird nicht gewertet.', 'error');
            }
        }

        S.board = puzzle.slice();
        S.solution = solution.slice();
        S.given = puzzle.map(v => v !== 0);
        S.notes = new Array(81).fill(0);

        // Fortschritt eines laufenden Tagesversuchs übernehmen: gleiche Session
        // und gleiches Rätsel. Die Wertung bleibt die Serverzeit.
        if (pendingResume) {
            const saved = pendingResume;
            pendingResume = null;
            const samePuzzle = Array.isArray(saved.board) && saved.board.length === 81
                && Array.isArray(saved.given) && saved.given.length === 81
                && saved.given.every((g, i) => !!g === S.given[i]);
            if (S.token && saved.token === S.token && samePuzzle) {
                S.board = saved.board.map(v => parseInt(v, 10) || 0);
                S.notes = Array.isArray(saved.notes) ? saved.notes.slice() : S.notes;
                while (S.notes.length < 81) S.notes.push(0);
                S.time = Math.max(0, saved.time | 0);
                S.errors = Math.max(0, saved.errors | 0);
            }
        }

        // Serverzähler haben Vorrang vor einem evtl. veralteten lokalen Save.
        if (serverHintMeta) applyServerHintMeta(serverHintMeta);

        startTimer();
        saveNow();
        render();
    }

    async function win() {
        S.finished = true;
        stopTimer();

        // Spielstand löschen – Rätsel ist gelöst
        P.clearSave(GAME_KEY).catch(() => {});

        let awarded = null;
        if (S.token) {
            // Server prüft das Gitter und nimmt die Zeit aus der Session.
            awarded = await P.submitResult(S.token, { grid: S.board.slice() });
            S.token = null;
        }

        let note = '';
        if (P.isGuest) {
            note = Result.guestNote({ localSave: true });
        } else if (!awarded) {
            note = 'Die Wertung konnte nicht gespeichert werden.';
        }

        const actions = [];
        if (!DAILY) {
            actions.push({ label: 'Neues Spiel', variant: 'primary', onClick: () => newGame(S.diff) });
            actions.push({
                label: 'Schwierigkeit wählen',
                onClick: () => {
                    const picker = document.querySelector('#diff-picker .diff-btn.active') || document.querySelector('#diff-picker .diff-btn');
                    if (picker) picker.focus();
                },
            });
        }

        Result.show({
            gameKey: GAME_KEY,
            difficulty: S.diff,
            daily: DAILY,
            dailyRank: true,
            tone: 'win',
            title: 'Rätsel gelöst!',
            subtitle: 'Zeit ' + P.formatTime(S.time) + ' · ' + S.errors + ' Fehler · ' + (S.hintsUsed + S.paidHints) + ' Hinweise',
            stats: [
                { label: 'Zeit', value: P.formatTime(S.time) },
                { label: 'Fehler', value: S.errors },
                { label: 'Hinweise', value: S.hintsUsed + S.paidHints },
            ],
            rewardHtml: Result.rewardHtml(awarded),
            note: note,
            quickStart: !DAILY && (P.isGuest || !!awarded),
            quickStartDelay: 350,
            quickStartReducedDelay: 90,
            actions: actions,
        });
        render();
    }

    // ============================================================= EVENTS

    buildBoard();
    S.hintMarks = Math.max(0, parseInt($('btn-hint').dataset.marks || '0', 10) || 0);
    document.querySelectorAll('#diff-picker .diff-btn').forEach(btn =>
        btn.addEventListener('click', () => newGame(btn.dataset.diff)));

    $('btn-new').addEventListener('click', () => newGame(S.diff));
    $('btn-pause').addEventListener('click', () => setPaused(!S.paused));
    $('btn-resume').addEventListener('click', () => setPaused(false));
    $('btn-hint').addEventListener('click', useHint);

    const notesBtn = $('btn-notes');
    notesBtn.addEventListener('click', () => {
        S.noteMode = !S.noteMode;
        notesBtn.classList.toggle('active', S.noteMode);
        notesBtn.setAttribute('aria-pressed', S.noteMode ? 'true' : 'false');
        notesBtn.innerHTML = S.noteMode ? 'Notizen: AN' : 'Notizen';
    });

    root.querySelectorAll('#numpad .gp-num').forEach(btn => {
        const d = parseInt(btn.dataset.num, 10);
        if (d >= 1) padBtns[d] = btn;
        btn.addEventListener('click', () => inputDigit(d));
    });

    document.addEventListener('keydown', (e) => {
        if (root.offsetParent === null) return;             // Seite nicht sichtbar
        if (Result.isOpen()) return;                        // Result-Hub offen
        if (S.finished || S.paused) return;
        const tag = (e.target.tagName || '').toLowerCase();
        if (tag === 'input' || tag === 'textarea' || tag === 'select') return;

        if (e.key >= '1' && e.key <= '9') { inputDigit(parseInt(e.key, 10)); e.preventDefault(); return; }
        if (e.key === '0' || e.key === 'Backspace' || e.key === 'Delete') { inputDigit(0); e.preventDefault(); return; }

        const moves = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -9, ArrowDown: 9 };
        if (e.key in moves) {
            if (S.sel < 0) S.sel = 40;
            else {
                const next = S.sel + moves[e.key];
                if (next >= 0 && next < 81) {
                    // Zeilensprung bei Links/Rechts verhindern? Sudoku-üblich: erlaubt.
                    S.sel = next;
                }
            }
            render();
            e.preventDefault();
        }
    });

    // ============================================================= START

    (async function init() {
        // Gespeicherten Spielstand anbieten
        try {
            const state = await P.loadGame(GAME_KEY);
            if (state && state.board && state.solution) {
                const hasProgress = state.board.some((v, i) => !state.given[i] && v !== 0);
                if (hasProgress && DAILY) {
                    // Ein zweiter Lauf ist ausgeschlossen – der Versuch läuft
                    // weiter, sobald das Token zur Session passt. Keine
                    // Rückfrage, die den Fortschritt verwerfen könnte.
                    pendingResume = state;
                } else if (hasProgress) {
                    const go = await P.confirm(
                        'Dein gespeichertes Sudoku (' + (state.difficulty || 'easy') + ') wurde gefunden – möchtest du fortsetzen?',
                        { title: 'Spielstand gefunden', okLabel: 'Fortsetzen', cancelLabel: 'Neues Rätsel' }
                    );
                    if (go) {
                        restoreState(state);
                        S.finished = false;
                        document.querySelectorAll('#diff-picker .diff-btn').forEach(b =>
                            b.classList.toggle('active', b.dataset.diff === S.diff));
                        if (!P.isGuest && S.token) {
                            const synced = await loadServerPuzzle(S.token);
                            if (synced && synced.ok) applyServerHintMeta(synced);
                        }
                        startTimer();
                        render();
                        S.loaded = true;
                        return;
                    } else {
                        P.clearSave(GAME_KEY).catch(() => {});
                    }
                }
            }
        } catch (e) { /* fallback: neues Spiel */ }

        S.loaded = true;
        const bossStart = new URLSearchParams(location.search).get('boss') === '1'
            && root.querySelector('#diff-picker .diff-btn[data-diff="boss"]') !== null;
        // Direktlink aus der Rangliste (?difficulty=hard) übernimmt die Stufe.
        const ladder = ['easy', 'medium', 'hard'];
        if (root.querySelector('#diff-picker .diff-btn[data-diff="boss"]')) ladder.push('boss');
        const startDiff = bossStart ? 'boss' : P.difficultyFromUrl(ladder, 'easy');
        if (P.startGate) {
            P.startGate(function () { newGame(startDiff, true); }, { daily: DAILY });
        } else {
            newGame(startDiff, true);
        }
    })();

})();
