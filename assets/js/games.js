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
  const slots = Array.prototype.slice.call(grid.querySelectorAll('.game-slot'));
  let category = 'all';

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

  if (search) search.addEventListener('input', apply);

  apply();
})();
