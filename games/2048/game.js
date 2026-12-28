/**
 * NEXUS Arcade – 2048
 * Klassisches 2048 mit Animationen, Keyboard (Pfeile/WASD), Touch-Swipe,
 * Auto-Speichern & Fortsetzen und Plattform-Punktevergabe.
 */
(function () {
    'use strict';

    const root = document.querySelector('.gp-2048');
    if (!root) return;

    const GAME_KEY = 'g2048';
    const $ = (id) => document.getElementById(id);
    const P = window.Platform;
    const Result = window.GameResult;

    // ------------------------------------------------------------- Zustand
    const S = {
        grid: new Array(16).fill(0),   // Werte 0/2/4/...
        tiles: new Map(),              // id -> {value, r, c, el}
        nextId: 1,
        score: 0,
        best: 0,
        serverBest: 0,
        duration: 0,
        moves: 0,
        started: false,
        finished: false,               // Runde abgeschlossen (eingereicht)
        won: false,                    // 2048 erreicht
        winShown: false,
        token: null,
        busy: false,                   // verhindert Input während Animation
        seed: 0,                       // Seed der Partie (Server-Replay)
        rng: null,                     // mulberry32-Funktion
        movesLog: [],                  // Zugfolge 0..3 (Server-Replay)
    };

    let timerId = null;
    let saveTimerId = null;
    let moveTimerId = null;   // Nachlauf der Slide-Animation (110 ms)

    const tilesEl = $('tiles');
    const boardEl = $('board');

    // ------------------------------------------------------------- Effekt-Slot
    // Funken beim Verschmelzen: reine Anzeige, eigener Layer außerhalb der
    // Kacheln und außerhalb von S (kein Einfluss auf Züge, Timer oder Speichern).
    const FX_IDS = ['sparks', 'stars', 'gold'];
    let sparkLayer = null;

    function effectActive() {
        return window.GameEffects ? window.GameEffects.effectId(root, FX_IDS, GAME_KEY) : '';
    }

    function ensureSparkLayer() {
        if (sparkLayer && sparkLayer.parentNode) return sparkLayer;
        if (!boardEl) return null;
        let layer = boardEl.querySelector('.gp-sparks');
        if (!layer) {
            layer = document.createElement('div');
            layer.className = 'gp-sparks';
            layer.setAttribute('aria-hidden', 'true');
            boardEl.appendChild(layer);
        }
        sparkLayer = layer;
        return layer;
    }

    function mergeSparks(positions) {
        if (!window.GameEffects) return;
        const effect = effectActive();
        if (!effect || !positions.length) {
            window.GameEffects.markApplied(root, '');
            return;
        }
        const layer = ensureSparkLayer();
        if (!layer) return;
        const created = window.GameEffects.burst(layer, positions, {
            perPoint: 6,
            max: 24,
            lifeMs: 400,
            kind: effect === 'stars' ? 'star' : 'spark',
            gameKey: GAME_KEY,
            allowed: true,
        });
        if (created > 0) window.GameEffects.markApplied(root, effect);
    }

    // ------------------------------------------------------------- Hilfen

    function emptyCells() {
        const out = [];
        for (let i = 0; i < 16; i++) if (S.grid[i] === 0) out.push(i);
        return out;
    }

    /** Zufalls-Seed (32 Bit). */
    function randomSeed() {
        try {
            const buf = new Uint32Array(1);
            crypto.getRandomValues(buf);
            return buf[0] >>> 0;
        } catch (e) {
            return Math.floor(Math.random() * 4294967296) >>> 0;
        }
    }

    /**
     * mulberry32 – MUSS bit-identisch zu rng2048_next() in
     * includes/game2048.php sein, damit der Server die Partie nachspielen kann.
     */
    function createRng(state) {
        let a = state | 0;
        const next = function () {
            a = (a + 0x6D2B79F5) | 0;
            let t = Math.imul(a ^ (a >>> 15), 1 | a);
            t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
            return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
        };
        next.state = function () { return a >>> 0; };
        return next;
    }

    function tileClass(value) {
        if (value >= 8192) return 't8192';
        return 't' + value;
    }

    function setPos(el, r, c) {
        el.style.setProperty('--r', r);
        el.style.setProperty('--c', c);
    }

    function createTile(r, c, value, spawn) {
        const id = S.nextId++;
        const el = document.createElement('div');
        el.className = 'gp-tile ' + tileClass(value) + (spawn ? ' spawn' : '');
        el.textContent = value;
        setPos(el, r, c);
        tilesEl.appendChild(el);
        const tile = { value, r, c, el };
        S.tiles.set(id, tile);
        S.grid[r * 4 + c] = value;
        return id;
    }

    function removeTileEl(tile) {
        tile.el.remove();
    }

    function updateHud() {
        $('hud-score').textContent = S.score.toLocaleString('de-DE');
        $('hud-best').textContent = S.best.toLocaleString('de-DE');
        $('hud-time').textContent = P.formatTime(S.duration);
        $('btn-finish').disabled = !S.started || S.finished;
    }

    // ------------------------------------------------------------- Bewegung

    /** Liefert die Indizes einer Linie in Bewegungsrichtung. */
    function lineIndices(dir, n) {
        // dir: 0=oben 1=rechts 2=unten 3=links ; n = Zeile/Spalte 0..3
        const line = [];
        for (let k = 0; k < 4; k++) {
            let r, c;
            if (dir === 3) { r = n; c = k; }              // links: von links nach rechts
            else if (dir === 1) { r = n; c = 3 - k; }     // rechts: von rechts nach links
            else if (dir === 0) { r = k; c = n; }         // oben: von oben nach unten
            else { r = 3 - k; c = n; }                    // unten
            line.push(r * 4 + c);
        }
        return line;
    }

    /**
     * Führt einen Zug aus. Gibt true zurück, wenn sich etwas bewegt hat.
     * dir: 0=oben, 1=rechts, 2=unten, 3=links
     */
    function move(dir) {
        if (S.busy || S.finished) return;
        if (!S.started) return;

        let moved = false;
        let maxTile = 0;
        const mergedThisMove = [];
        const doomed = [];

        for (let n = 0; n < 4; n++) {
            const line = lineIndices(dir, n);
            const tileIds = line.map(i => keyAt(i)).filter(Boolean);

            // Komprimieren + Verschmelzen
            const result = [];
            let skip = false;
            for (let i = 0; i < tileIds.length; i++) {
                if (skip) { skip = false; continue; }
                const t1 = S.tiles.get(tileIds[i]);
                if (i + 1 < tileIds.length) {
                    const t2 = S.tiles.get(tileIds[i + 1]);
                    if (t1.value === t2.value) {
                        // verschmelzen: t1 wird verdoppelt, t2 gleitet nach und verschwindet
                        t1.value *= 2;
                        S.score += t1.value;
                        result.push({ id: tileIds[i], merged: true });
                        const targetIdx = line[result.length - 1];
                        setPos(t2.el, Math.floor(targetIdx / 4), targetIdx % 4);
                        doomed.push(t2.el);
                        S.tiles.delete(tileIds[i + 1]);
                        mergedThisMove.push(tileIds[i]);
                        skip = true;
                        moved = true;
                        continue;
                    }
                }
                result.push({ id: tileIds[i], merged: false });
            }

            // Positionen neu zuweisen
            result.forEach((entry, pos) => {
                const idx = line[pos];
                const t = S.tiles.get(entry.id);
                const nr = Math.floor(idx / 4), nc = idx % 4;
                if (t.r !== nr || t.c !== nc) moved = true;
                t.r = nr; t.c = nc;
                setPos(t.el, nr, nc);
            });

            // Grid-Zeile neu aufbauen
            line.forEach((idx, pos) => {
                S.grid[idx] = pos < result.length ? S.tiles.get(result[pos].id).value : 0;
            });
        }

        if (!moved) return;

        S.moves++;
        S.movesLog.push(dir);
        S.busy = true;

        // Merge-Werte nach der Slide-Animation updaten + Pop
        moveTimerId = setTimeout(() => {
            moveTimerId = null;
            doomed.forEach(el => el.remove());
            mergedThisMove.forEach(id => {
                const t = S.tiles.get(id);
                if (!t) return;
                t.el.className = 'gp-tile ' + tileClass(t.value) + ' merged';
                t.el.textContent = t.value;
                if (t.value > maxTile) maxTile = t.value;
                if (t.value >= 2048 && !S.won) {
                    S.won = true;
                    setTimeout(showWin, Platform.motionMs ? Platform.motionMs(GAME_KEY, 300, 80) : 300);
                }
            });
            // Funken genau im Verschmelzungszeitpunkt (nicht während des Gleitens).
            if (mergedThisMove.length) {
                const points = [];
                mergedThisMove.forEach(id => {
                    const t = S.tiles.get(id);
                    if (t) points.push({ r: t.r, c: t.c });
                });
                mergeSparks(points);
            }
            // Höchste Kachel tracken
            S.tiles.forEach(t => { if (t.value > maxTile) maxTile = t.value; });
            S.maxTile = maxTile;

            // Neue Kachel spawnen
            spawnRandom();
            S.busy = false;

            updateHud();
            saveSoon();

            if (isGameOver()) {
                setTimeout(function () { finishRound('gameover'); }, Platform.motionMs ? Platform.motionMs(GAME_KEY, 250, 70) : 250);
            }
        }, Platform.motionMs ? Platform.motionMs(GAME_KEY, 110, 20) : 110);

        updateBest();
    }

    function keyAt(idx) {
        for (const [id, t] of S.tiles) {
            if (t.r * 4 + t.c === idx) return id;
        }
        return null;
    }

    function spawnRandom() {
        const empty = emptyCells();
        if (!empty.length) return;
        const idx = empty[Math.floor(S.rng() * empty.length)];
        const value = S.rng() < 0.9 ? 2 : 4;
        createTile(Math.floor(idx / 4), idx % 4, value, true);
    }

    function isGameOver() {
        if (emptyCells().length) return false;
        // Nachbar-Vergleich
        for (let r = 0; r < 4; r++) {
            for (let c = 0; c < 4; c++) {
                const v = S.grid[r * 4 + c];
                if (c < 3 && S.grid[r * 4 + c + 1] === v) return false;
                if (r < 3 && S.grid[(r + 1) * 4 + c] === v) return false;
            }
        }
        return true;
    }

    // ------------------------------------------------------------- Bestwert

    function loadBest() {
        if (!P.isGuest) {
            S.best = S.serverBest;
            return;
        }
        try { S.best = parseInt(localStorage.getItem('nxs_2048_best') || '0', 10) || 0; }
        catch (e) { S.best = 0; /* gesperrt */ }
    }

    /** Vom Server gelieferten Bestwert übernehmen (nach der Wertung). */
    function applyBest(best) {
        const value = parseInt(best, 10);
        if (Number.isFinite(value) && value >= 0) S.serverBest = value;
        loadBest();
        updateHud();
    }

    function updateBest() {
        // Gäste führen ihren Bestwert lokal. Bei eingeloggten Nutzern kommt er
        // ausschließlich aus der serverseitigen Wertung.
        if (P.isGuest && S.score > S.best) {
            S.best = S.score;
            try { localStorage.setItem('nxs_2048_best', String(S.best)); } catch (e) {}
        }
    }

    // ------------------------------------------------------------- Timer

    function startTimer() {
        if (timerId) return;
        timerId = setInterval(() => {
            if (S.finished || document.hidden) return;
            S.duration++;
            $('hud-time').textContent = P.formatTime(S.duration);
        }, 1000);
    }

    // ------------------------------------------------------------- Speichern

    function snapshot() {
        return {
            grid: S.grid.slice(),
            score: S.score,
            duration: S.duration,
            won: S.won,
            started: S.started,
            seed: S.seed,
            rng_state: S.rng ? S.rng.state() : 0,
            moves: S.movesLog.slice(),
        };
    }

    function saveSoon() {
        if (saveTimerId) return;
        saveTimerId = setTimeout(() => { saveTimerId = null; saveNow(); }, 1200);
    }

    function saveNow() {
        if (!S.started || S.finished) return;
        P.saveGame(GAME_KEY, snapshot()).catch(() => {});
    }

    document.addEventListener('visibilitychange', () => {
        if (document.hidden) saveNow();
    });

    // ------------------------------------------------------------- Spielsteuerung

    function clearBoard() {
        if (window.GameEffects) {
            if (sparkLayer) window.GameEffects.clearLayer(sparkLayer);
            window.GameEffects.markApplied(root, '');
        }
        tilesEl.innerHTML = '';
        S.tiles.clear();
        S.grid = new Array(16).fill(0);
    }

    async function newGame(skipConfirm) {
        if (!skipConfirm && S.started && !S.finished && S.score > 0) {
            const go = await P.confirm('Neues Spiel starten? Der aktuelle Spielstand geht verloren.', {
                title: 'Neues Spiel', okLabel: 'Neu starten', danger: true,
            });
            if (!go) return;
        }

        // Ein noch laufender Zug darf nicht in die neue Runde spawnen.
        if (moveTimerId) { clearTimeout(moveTimerId); moveTimerId = null; }
        S.busy = false;

        if (P.hideStartGate) P.hideStartGate();
        clearBoard();
        S.score = 0;
        S.duration = 0;
        S.moves = 0;
        S.won = false;
        S.winShown = false;
        S.finished = false;
        S.maxTile = 0;
        Result.hide();

        S.started = true;

        // Deterministischer Zufall: Seed + Zugfolge erlauben dem Server,
        // die Partie nachzuspielen (Score-Prüfung).
        S.seed = randomSeed();
        S.rng = createRng(S.seed);
        S.movesLog = [];

        createTile(Math.floor(S.rng() * 4), Math.floor(S.rng() * 4), S.rng() < 0.9 ? 2 : 4, true);
        spawnRandom();

        if (!P.isGuest && !S.token) {
            S.token = await P.startSession(GAME_KEY, 'easy');
        }

        startTimer();
        updateHud();
        saveNow();
    }

    /** Runde abschließen: Ergebnis einreichen, Spielstand löschen, Overlay zeigen. */
    async function finishRound(reason) {
        if (S.finished || !S.started) return;
        S.finished = true;
        if (timerId) { clearInterval(timerId); timerId = null; }

        // Bestwert sichern
        updateBest();

        // Spielstand entfernen
        P.clearSave(GAME_KEY).catch(() => {});

        // Ergebnis einreichen
        let awarded = null;
        if (S.token) {
            const maxTile = S.maxTile || Math.max(...S.grid, ...[...S.tiles.values()].map(t => t.value), 0);
            awarded = await P.submitResult(S.token, {
                score: S.score,
                max_tile: maxTile,
                duration_seconds: S.duration,
                seed: S.seed,
                moves: S.movesLog,
            });
            S.token = null;
        }

        if (awarded) applyBest(awarded.best);
        showResult(reason, awarded);
    }

    // ------------------------------------------------------------- Overlays

    function showWin() {
        if (S.winShown || S.finished) return;
        S.winShown = true;
        Result.show({
            gameKey: GAME_KEY,
            tone: 'win',
            kicker: '2048 erreicht',
            title: 'Du hast 2048 erreicht!',
            subtitle: 'Kämpfe weiter für einen höheren Score – oder beende die Runde.',
            stats: resultStats(),
            actions: [
                { label: 'Weiterspielen', variant: 'primary' },
                { label: 'Runde beenden', onClick: () => finishRound('won') },
            ],
            autoActions: false,
        });
    }

    function resultStats() {
        const maxTile = S.maxTile || Math.max(0, ...S.grid);
        return [
            { label: 'Score', value: S.score.toLocaleString('de-DE') },
            { label: 'Höchste Kachel', value: maxTile || '–' },
            { label: 'Zeit', value: P.formatTime(S.duration) },
        ];
    }

    function showResult(reason, awarded) {
        const titles = {
            gameover: 'Spiel vorbei!',
            won: '2048 gemeistert!',
            manual: 'Runde beendet',
        };
        let note = '';
        if (P.isGuest) {
            note = Result.guestNote({ localBest: true });
        } else if (!awarded) {
            note = 'Die Wertung konnte nicht gespeichert werden.';
        }

        Result.show({
            gameKey: GAME_KEY,
            tone: reason === 'gameover' ? 'loss' : 'win',
            title: titles[reason] || 'Runde beendet',
            subtitle: reason === 'gameover'
                ? 'Kein Zug mehr möglich. Starte ein neues Spiel!'
                : 'Deine Runde ist abgeschlossen.',
            stats: resultStats(),
            rewardHtml: Result.rewardHtml(awarded),
            note: note,
            quickStart: P.isGuest || !!awarded,
            quickStartDelay: 350,
            quickStartReducedDelay: 90,
            actions: [
                { label: 'Neues Spiel', variant: 'primary', onClick: () => newGame(true) },
            ],
        });
        updateHud();
    }

    // ------------------------------------------------------------- Eingaben

    document.addEventListener('keydown', (e) => {
        if (root.offsetParent === null) return;
        if (Result.isOpen()) return;                     // Result-Hub offen → keine Züge
        const tag = (e.target.tagName || '').toLowerCase();
        if (tag === 'input' || tag === 'textarea' || tag === 'select') return;

        const map = {
            ArrowUp: 0, ArrowRight: 1, ArrowDown: 2, ArrowLeft: 3,
            w: 0, W: 0, d: 1, D: 1, s: 2, S: 2, a: 3, A: 3,
        };
        if (e.key in map) {
            e.preventDefault();
            move(map[e.key]);
        }
    });

    // On-Screen-D-Pad
    document.querySelectorAll('#dpad button').forEach(btn =>
        btn.addEventListener('click', () => move(parseInt(btn.dataset.dir, 10))));

    // Touch-Swipe
    let touchStart = null;
    boardEl.addEventListener('touchstart', (e) => {
        if (e.touches.length === 1) {
            touchStart = { x: e.touches[0].clientX, y: e.touches[0].clientY };
        }
    }, { passive: true });

    boardEl.addEventListener('touchmove', (e) => {
        if (touchStart) e.preventDefault();             // Seite soll nicht scrollen
    }, { passive: false });

    boardEl.addEventListener('touchend', (e) => {
        if (!touchStart) return;
        const dx = e.changedTouches[0].clientX - touchStart.x;
        const dy = e.changedTouches[0].clientY - touchStart.y;
        touchStart = null;
        if (Math.max(Math.abs(dx), Math.abs(dy)) < 24) return;
        if (Math.abs(dx) > Math.abs(dy)) move(dx > 0 ? 1 : 3);
        else move(dy > 0 ? 2 : 0);
    });

    // Buttons
    $('btn-new').addEventListener('click', () => newGame(false));
    $('btn-finish').addEventListener('click', () => finishRound('manual'));

    // ------------------------------------------------------------- START

    (async function init() {
        const initialBest = parseInt(root.getAttribute('data-best') || '0', 10);
        if (Number.isFinite(initialBest) && initialBest >= 0) S.serverBest = initialBest;
        loadBest();

        // Gespeicherten Spielstand anbieten
        try {
            const state = await P.loadGame(GAME_KEY);
            const resumable = state && state.grid && state.started && !state.won
                && state.grid.some(v => v > 0)
                && typeof state.seed === 'number' && Array.isArray(state.moves);
            if (resumable) {
                const go = await P.confirm(
                    'Dein gespeichertes 2048-Spiel (Score: ' + (state.score || 0).toLocaleString('de-DE') + ') wurde gefunden – fortsetzen?',
                    { title: 'Spielstand gefunden', okLabel: 'Fortsetzen', cancelLabel: 'Neues Spiel' }
                );
                if (go) {
                    S.grid = state.grid.slice();
                    S.score = state.score || 0;
                    S.duration = state.duration || 0;
                    S.won = !!state.won;
                    S.started = true;
                    S.finished = false;
                    S.seed = state.seed >>> 0;
                    S.movesLog = state.moves.map(function (d) { return parseInt(d, 10) || 0; });
                    S.moves = S.movesLog.length;
                    S.rng = createRng(typeof state.rng_state === 'number' ? state.rng_state : S.seed);

                    // Kacheln aus Grid rekonstruieren
                    for (let i = 0; i < 16; i++) {
                        if (S.grid[i] > 0) {
                            const r = Math.floor(i / 4), c = i % 4;
                            S.grid[i] = 0;               // createTile setzt Grid selbst
                            createTile(r, c, state.grid[i], false);
                        }
                    }
                    S.maxTile = Math.max(0, ...S.grid);
                    S.token = P.isGuest ? null : await P.startSession(GAME_KEY, 'easy');

                    startTimer();
                    updateHud();
                    return;
                } else {
                    P.clearSave(GAME_KEY).catch(() => {});
                }
            }
        } catch (e) { /* fallback */ }

        if (P.startGate) {
            P.startGate(function () { newGame(true); });
        } else {
            newGame(true);
        }
    })();
})();
