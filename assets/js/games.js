/**
 * NEXUS Arcade – Spieleübersicht
 * ============================================================
 * Kategorie-Chips und Suchfeld filtern die vorhandenen Kacheln im Browser
 * (kein Nachladen): Jede Kachel steht in einem .game-slot mit data-cat und
 * data-search, der Slot wird einfach versteckt.
 */
(function () {
  'use strict';

  const grid = document.getElementById('games-grid');
  if (!grid) return;

  const chips = document.getElementById('games-chips');
  const search = document.getElementById('games-search');
  const empty = document.getElementById('games-empty');
  const sortBar = document.getElementById('games-sort');
  const slots = Array.prototype.slice.call(grid.querySelectorAll('.game-slot'));
  let category = grid.getAttribute('data-initial-cat') || 'all';
  let sortMode = 'popular';

  if (search && !search.value) {
    search.value = grid.getAttribute('data-initial-q') || '';
  }

  const num = function (slot, attr) {
    return parseInt(slot.getAttribute(attr) || '0', 10) || 0;
  };

  /** Server liefert bereits nach Beliebtheit; Kategorie gruppiert alphabetisch. */
  function sortSlots() {
    const ordered = slots.slice().sort(function (a, b) {
      if (sortMode === 'category') {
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

  function apply() {
    const q = ((search && search.value) || '').trim().toLowerCase();
    let shown = 0;

    slots.forEach(function (slot) {
      const okCat = category === 'all' || slot.getAttribute('data-cat') === category;
      const okText = !q || (slot.getAttribute('data-search') || '').indexOf(q) !== -1;
      const show = okCat && okText;
      slot.hidden = !show;
      if (show) shown++;
    });

    if (empty) empty.hidden = shown !== 0;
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
      sortMode = btn.getAttribute('data-sort') === 'category' ? 'category' : 'popular';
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
