/**
 * NEXUS Arcade – Spieleübersicht
 * ============================================================
 * Kategorie-Chips und Suchfeld filtern die vorhandenen Kacheln im Browser
 * (kein Nachladen): Jede Kachel steht in einem .game-slot mit data-cat und
 * data-search, der Slot wird einfach versteckt.
 *
 * Sortierung:
 *   - popular:  nach Beliebtheit (data-plays, Serverreihenfolge)
 *   - category: nach Kategorie, dann Sortiernummer
 *   - mine:     „Meine Spiele“ – Lieblingsspiel aus dem Pin zuerst, danach
 *               nach eigenen Runden; selten gespielte Kacheln (weniger als
 *               data-mine-min eigene Runden) werden ausgeblendet
 */
(function () {
  'use strict';

  const grid = document.getElementById('games-grid');
  if (!grid) return;

  const chips = document.getElementById('games-chips');
  const search = document.getElementById('games-search');
  const empty = document.getElementById('games-empty');
  const sortBar = document.getElementById('games-sort');
  const sortNote = document.getElementById('games-sort-note');
  const slots = Array.prototype.slice.call(grid.querySelectorAll('.game-slot'));
  const emptyDefaultText = empty ? empty.textContent : '';
  // Schwelle kommt vom Server (data-mine-min); kein zweiter Wert im Skript.
  const mineMin = parseInt(grid.getAttribute('data-mine-min') || '0', 10) || 0;
  const mineEmptyText = 'Noch keine Lieblingsspiele: Spiele ein Spiel mindestens ' + mineMin + '-mal, dann erscheint es hier.';
  let category = grid.getAttribute('data-initial-cat') || 'all';
  let sortMode = 'popular';

  if (search && !search.value) {
    search.value = grid.getAttribute('data-initial-q') || '';
  }

  const num = function (slot, attr) {
    return parseInt(slot.getAttribute(attr) || '0', 10) || 0;
  };

  /** In „Meine Spiele“ bleiben eigene Spiele ab der Mindestrunde und das Lieblingsspiel sichtbar. */
  function inMine(slot) {
    return slot.getAttribute('data-fav') === '1' || num(slot, 'data-mine') >= mineMin;
  }

  /** Server liefert bereits nach Beliebtheit; Kategorie und „Meine Spiele“ ordnen um. */
  function sortSlots() {
    const ordered = slots.slice().sort(function (a, b) {
      if (sortMode === 'mine') {
        const byFav = num(b, 'data-fav') - num(a, 'data-fav');
        if (byFav !== 0) return byFav;
        const byMine = num(b, 'data-mine') - num(a, 'data-mine');
        if (byMine !== 0) return byMine;
        const byPlays = num(b, 'data-plays') - num(a, 'data-plays');
        if (byPlays !== 0) return byPlays;
      } else if (sortMode === 'category') {
        const byCat = (a.getAttribute('data-cat') || '').localeCompare(b.getAttribute('data-cat') || '', 'de');
        if (byCat !== 0) return byCat;
      } else {
        const byPlays = num(b, 'data-plays') - num(a, 'data-plays');
        if (byPlays !== 0) return byPlays;
      }
      return num(a, 'data-order') - num(b, 'data-order');
    });
    ordered.forEach(function (slot) { grid.appendChild(slot); });
  }

  /** Chip-Zähler: in „Meine Spiele“ nur die sichtbaren Spiele, sonst der Katalogstand. */
  function updateCounts() {
    if (!chips) return;
    Array.prototype.forEach.call(chips.querySelectorAll('[data-cat]'), function (btn) {
      const countEl = btn.querySelector('.chip-count');
      if (!countEl) return;
      if (sortMode !== 'mine') {
        countEl.textContent = countEl.getAttribute('data-total') || countEl.textContent;
        return;
      }
      const cat = btn.getAttribute('data-cat');
      let n = 0;
      slots.forEach(function (slot) {
        if ((cat === 'all' || slot.getAttribute('data-cat') === cat) && inMine(slot)) n++;
      });
      countEl.textContent = String(n);
    });
  }

  function apply() {
    const q = ((search && search.value) || '').trim().toLowerCase();
    const mineTotal = sortMode === 'mine' ? slots.filter(inMine).length : slots.length;
    let shown = 0;

    slots.forEach(function (slot) {
      const okCat = category === 'all' || slot.getAttribute('data-cat') === category;
      const okText = !q || (slot.getAttribute('data-search') || '').indexOf(q) !== -1;
      const okMine = sortMode !== 'mine' || inMine(slot);
      const show = okCat && okText && okMine;
      slot.hidden = !show;
      if (show) shown++;
    });

    grid.classList.toggle('is-mine', sortMode === 'mine');
    if (sortNote) sortNote.hidden = sortMode !== 'mine';
    if (empty) {
      empty.hidden = shown !== 0;
      empty.textContent = sortMode === 'mine' && mineTotal === 0 ? mineEmptyText : emptyDefaultText;
    }
    updateCounts();
  }

  if (chips && category !== 'all') {
    Array.prototype.forEach.call(chips.querySelectorAll('[data-cat]'), function (b) {
      const on = b.getAttribute('data-cat') === category;
      b.classList.toggle('active', on);
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
  }

  if (chips) {
    chips.addEventListener('click', function (ev) {
      const btn = ev.target.closest('[data-cat]');
      if (!btn || !chips.contains(btn)) return;
      category = btn.getAttribute('data-cat');
      Array.prototype.forEach.call(chips.querySelectorAll('[data-cat]'), function (b) {
        const on = b === btn;
        b.classList.toggle('active', on);
        b.setAttribute('aria-pressed', on ? 'true' : 'false');
      });
      apply();
    });
  }

  if (sortBar) {
    sortBar.addEventListener('click', function (ev) {
      const btn = ev.target.closest('[data-sort]');
      if (!btn || !sortBar.contains(btn)) return;
      const mode = btn.getAttribute('data-sort');
      sortMode = mode === 'category' ? 'category' : (mode === 'mine' ? 'mine' : 'popular');
      Array.prototype.forEach.call(sortBar.querySelectorAll('[data-sort]'), function (b) {
        const on = b === btn;
        b.classList.toggle('active', on);
        b.setAttribute('aria-pressed', on ? 'true' : 'false');
      });
      sortSlots();
      apply();
    });
  }

  if (search) search.addEventListener('input', apply);

  apply();
})();
