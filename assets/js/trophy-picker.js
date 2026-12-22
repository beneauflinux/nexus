(function () {
  'use strict';

  var LIMIT = 3;
  var TEXT_INVALID = 'Ungültige Aktion für die Trophäen-Vitrine.';
  var TEXT_NO_SHOWCASE = 'Dafür brauchst du die Trophäen-Vitrine aus dem Shop.';
  var FILTERS = ['all', 'rare', 'recent'];

  function slotLockedText(slot) {
    return 'Platz ' + slot + ' ist nicht freigeschaltet. Kaufe ihn im Profil-Editor.';
  }

  /** Drei Plätze, Index 0 = Platz 1; 0 bedeutet frei. */
  function cleanSlots(slots) {
    var out = [0, 0, 0];
    var seen = {};
    if (!slots) return out;
    for (var i = 0; i < LIMIT; i++) {
      var n = parseInt(slots[i], 10);
      if (!isNaN(n) && n > 0 && !seen[n]) {
        out[i] = n;
        seen[n] = true;
      }
    }
    return out;
  }

  /**
   * Wendet eine Aktion auf die drei festen Plätze an.
   * Gleiche Regeln und Texte wie trophy_showcase_apply_action() in PHP.
   *
   * Aktionen: pick:<platz>:<id> (setzen oder ersetzen), remove:<platz> (leeren).
   */
  function applyAction(slots, action, maxSlots) {
    var limit = typeof maxSlots === 'number' && maxSlots >= 0 ? Math.min(LIMIT, Math.floor(maxSlots)) : LIMIT;
    var current = cleanSlots(slots);
    function fail(message) { return { ok: false, slots: current, error: message }; }
    var parts = String(action || '').trim().split(':');
    var kind = parts[0] || '';

    if (kind === 'pick') {
      if (parts.length !== 3 || !/^\d+$/.test(parts[1]) || !/^\d+$/.test(parts[2])) return fail(TEXT_INVALID);
      var slot = parseInt(parts[1], 10);
      var id = parseInt(parts[2], 10);
      if (slot < 1 || slot > LIMIT || !(id > 0)) return fail(TEXT_INVALID);
      if (limit < 1) return fail(TEXT_NO_SHOWCASE);
      if (slot > limit) return fail(slotLockedText(slot));
      var existing = current.indexOf(id);
      if (existing !== -1) {
        if (existing === slot - 1) return fail('Dieser Erfolg steht bereits auf Platz ' + slot + '.');
        return fail('Dieser Erfolg steht bereits in deiner Vitrine.');
      }
      current[slot - 1] = id;
      return { ok: true, slots: current, error: '' };
    }

    if (kind === 'remove') {
      if (parts.length !== 2 || !/^\d+$/.test(parts[1])) return fail(TEXT_INVALID);
      var rslot = parseInt(parts[1], 10);
      if (rslot < 1 || rslot > LIMIT) return fail(TEXT_INVALID);
      if (limit < 1) return fail(TEXT_NO_SHOWCASE);
      if (rslot > limit) return fail(slotLockedText(rslot));
      if (!current[rslot - 1]) return fail('Auf Platz ' + rslot + ' steht kein Erfolg.');
      current[rslot - 1] = 0;
      return { ok: true, slots: current, error: '' };
    }

    return fail(TEXT_INVALID);
  }

  function matches(text, query) {
    var q = String(query || '').trim().toLowerCase();
    if (q === '') return true;
    return String(text || '').toLowerCase().indexOf(q) !== -1;
  }

  /**
   * Filtert Karten nach Suche, Schnellfilter und Spiel.
   * cards: [{ search, game, rare, recent }]; options: { query, filter, game }.
   * filter: 'all' | 'rare' | 'recent' (Neueste = in den letzten 30 Tagen).
   */
  function filterCards(cards, options) {
    var opts = options || {};
    var query = opts.query || '';
    var filter = FILTERS.indexOf(opts.filter) !== -1 ? opts.filter : 'all';
    var game = opts.game || '';
    return (cards || []).filter(function (card) {
      if (!card) return false;
      if (filter === 'rare' && !card.rare) return false;
      if (filter === 'recent' && !card.recent) return false;
      if (game !== '' && card.game !== game) return false;
      return matches(card.search, query);
    });
  }

  /**
   * Sortiert eine Kopie der Liste; die Eingabe bleibt unverändert.
   * 'default' behält die Reihenfolge, 'rarest' sortiert nach Seltenheit
   * (kleinster Spieleranteil zuerst), 'newest'/'oldest' nach Freischaltdatum,
   * 'name' alphabetisch.
   */
  function sortCards(cards, sortKey) {
    var list = (cards || []).slice();
    function byOrder(a, b) { return (a.order || 0) - (b.order || 0); }
    function byName(a, b) {
      return String(a.name || '').localeCompare(String(b.name || ''), 'de') || byOrder(a, b);
    }
    if (sortKey === 'rarest') {
      list.sort(function (a, b) {
        return ((a.rarityPercent || 0) - (b.rarityPercent || 0))
          || ((a.rarityCount || 0) - (b.rarityCount || 0))
          || byName(a, b);
      });
    } else if (sortKey === 'newest') {
      list.sort(function (a, b) {
        return ((b.unlockedTs || 0) - (a.unlockedTs || 0)) || byOrder(a, b);
      });
    } else if (sortKey === 'oldest') {
      list.sort(function (a, b) {
        return ((a.unlockedTs || 0) - (b.unlockedTs || 0)) || byOrder(a, b);
      });
    } else if (sortKey === 'name') {
      list.sort(byName);
    }
    return list;
  }

  function init() {
    var section = document.querySelector('[data-trophy-vitrine]');
    var form = document.getElementById('trophy-vitrine-form');
    if (!section || !form) return;
    var slotsList = document.getElementById('trophy-vitrine-slots');
    var statusEl = document.getElementById('trophy-vitrine-status');
    var countEl = document.getElementById('trophy-vitrine-count');
    var picker = section.querySelector('[data-trophy-picker]');
    var pickerTitle = document.getElementById('trophy-picker-title');
    var search = section.querySelector('[data-trophy-search]');
    var emptyEl = document.getElementById('trophy-picker-empty');
    var gameSelect = section.querySelector('[data-trophy-game]');
    var sortSelect = section.querySelector('[data-trophy-sort]');
    var filterButtons = Array.prototype.slice.call(section.querySelectorAll('[data-trophy-filter]'));
    var hiddenInputs = form.querySelectorAll('[data-trophy-hidden]');
    var cards = Array.prototype.slice.call(section.querySelectorAll('[data-trophy-card]'));
    if (!slotsList || !statusEl || !picker || !hiddenInputs.length || hiddenInputs.length < LIMIT || !cards.length) return;

    var maxSlots = parseInt(section.getAttribute('data-trophy-max-slots'), 10);
    if (!(maxSlots >= 1)) maxSlots = LIMIT;
    if (maxSlots > LIMIT) maxSlots = LIMIT;

    var cardModels = cards.map(function (card, index) {
      var id = parseInt(card.getAttribute('data-id'), 10);
      return {
        el: card,
        groupEl: card.closest ? card.closest('[data-trophy-group]') : null,
        order: index,
        id: id,
        name: card.getAttribute('data-name') || '',
        icon: card.getAttribute('data-icon') || '',
        game: card.getAttribute('data-game') || '',
        date: card.getAttribute('data-date') || '',
        desc: card.getAttribute('data-desc') || '',
        rarity: card.getAttribute('data-rarity') || '',
        rare: card.getAttribute('data-rare') === '1',
        recent: card.getAttribute('data-recent') === '1',
        rarityPercent: parseInt(card.getAttribute('data-rarity-pct'), 10) || 0,
        rarityCount: parseInt(card.getAttribute('data-rarity-count'), 10) || 0,
        unlockedTs: parseInt(card.getAttribute('data-unlocked-ts'), 10) || 0,
        search: card.getAttribute('data-search') || ''
      };
    }).filter(function (model) { return model.id > 0 && model.el && model.groupEl; });

    var items = {};
    cardModels.forEach(function (model) { items[model.id] = model; });

    var slotButtons = {};
    for (var sb = 1; sb <= LIMIT; sb++) {
      var li = slotsList.querySelector('.pe-trophy-slot[data-slot="' + sb + '"]');
      var btn = li ? li.querySelector('[data-trophy-slot-open="' + sb + '"]') : null;
      if (btn) slotButtons[sb] = btn;
    }

    var state = [0, 0, 0];
    for (var h = 0; h < LIMIT; h++) {
      var value = parseInt(hiddenInputs[h].value, 10);
      if (value > 0 && items[value] && state.indexOf(value) === -1) state[h] = value;
    }

    var filterState = { filter: 'all', game: '', sort: 'default' };

    var activeSlot = parseInt(section.getAttribute('data-trophy-active-slot'), 10);
    if (!(activeSlot >= 1 && activeSlot <= maxSlots)) activeSlot = 0;

    function el(tag, className, text) {
      var node = document.createElement(tag);
      if (className) node.className = className;
      if (text !== undefined && text !== null) node.textContent = String(text);
      return node;
    }

    function renderSlots() {
      for (var i = 0; i < LIMIT; i++) {
        var slotNum = i + 1;
        var slotBtn = slotButtons[slotNum];
        if (!slotBtn) continue;
        var item = state[i] && items[state[i]] ? items[state[i]] : null;
        while (slotBtn.firstChild) slotBtn.removeChild(slotBtn.firstChild);
        slotBtn.appendChild(el('span', 'pe-trophy-slot-num', 'Platz ' + slotNum));
        if (!item) {
          var empty = el('span', 'pe-trophy-slot-empty');
          var plus = el('span', 'pe-trophy-slot-plus', '+');
          plus.setAttribute('aria-hidden', 'true');
          empty.appendChild(plus);
          empty.appendChild(document.createTextNode('Erfolg wählen'));
          slotBtn.appendChild(empty);
        } else {
          var main = el('span', 'pe-trophy-slot-main');
          var emblem = el('span', 'trophy-emblem');
          emblem.setAttribute('aria-hidden', 'true');
          if (window.Platform && typeof Platform.achievementIconHtml === 'function') {
            emblem.innerHTML = Platform.achievementIconHtml(item.icon, 18);
          }
          main.appendChild(emblem);
          var textWrap = el('span', 'trophy-text');
          textWrap.appendChild(el('strong', 'trophy-name', item.name));
          textWrap.appendChild(el('span', 'trophy-game', item.game + (item.date ? ' · ' + item.date : '')));
          if (item.rare) textWrap.appendChild(el('span', 'trophy-rare', 'Selten'));
          main.appendChild(textWrap);
          slotBtn.appendChild(main);
        }
        slotBtn.classList.toggle('is-filled', !!item);
        slotBtn.setAttribute('aria-label', 'Platz ' + slotNum + ': ' + (item ? item.name + ' – Erfolg wählen' : 'Erfolg wählen'));
      }
    }

    function renderHidden() {
      for (var i = 0; i < LIMIT; i++) {
        hiddenInputs[i].value = String(state[i] || 0);
      }
    }

    function renderCount() {
      if (!countEl) return;
      var used = 0;
      for (var i = 0; i < LIMIT; i++) if (state[i] > 0) used++;
      countEl.textContent = used + ' von ' + maxSlots + ' Plätzen belegt';
    }

    function renderSlotStates() {
      for (var s = 1; s <= LIMIT; s++) {
        var slotBtn = slotButtons[s];
        if (!slotBtn) continue;
        var isActive = s === activeSlot;
        slotBtn.classList.toggle('is-active', isActive);
        slotBtn.setAttribute('aria-expanded', isActive ? 'true' : 'false');
      }
    }

    function renderFilterControls() {
      filterButtons.forEach(function (btn) {
        var active = (btn.getAttribute('data-trophy-filter') || '') === filterState.filter;
        btn.classList.toggle('is-active', active);
        btn.setAttribute('aria-pressed', active ? 'true' : 'false');
      });
      if (gameSelect && gameSelect.value !== filterState.game) gameSelect.value = filterState.game;
      if (sortSelect && sortSelect.value !== filterState.sort) sortSelect.value = filterState.sort;
    }

    function renderCards() {
      for (var c = 0; c < cards.length; c++) {
        var card = cards[c];
        var id = parseInt(card.getAttribute('data-id'), 10);
        var pos = state.indexOf(id) + 1;
        card.classList.toggle('is-picked', pos > 0);
        card.classList.toggle('is-current', activeSlot > 0 && pos === activeSlot);
        var cardBtn = card.querySelector('[data-trophy-card-action]');
        if (!cardBtn) continue;
        var textEl = cardBtn.querySelector('[data-trophy-card-action-text]');
        var name = card.getAttribute('data-name') || '';
        if (activeSlot < 1) {
          cardBtn.hidden = true;
          continue;
        }
        cardBtn.hidden = false;
        if (pos === activeSlot) {
          cardBtn.disabled = false;
          cardBtn.value = 'remove:' + activeSlot;
          if (textEl) textEl.textContent = 'Entfernen';
          cardBtn.setAttribute('aria-label', name + ' aus Platz ' + activeSlot + ' entfernen');
          cardBtn.removeAttribute('title');
        } else if (pos > 0) {
          cardBtn.disabled = true;
          cardBtn.value = 'pick:' + activeSlot + ':' + id;
          if (textEl) textEl.textContent = 'Belegt Platz ' + pos;
          cardBtn.setAttribute('aria-label', name + ' steht bereits auf Platz ' + pos + ' in deiner Vitrine');
          cardBtn.setAttribute('title', 'Dieser Erfolg steht bereits in deiner Vitrine.');
        } else {
          cardBtn.disabled = false;
          cardBtn.value = 'pick:' + activeSlot + ':' + id;
          if (textEl) textEl.textContent = 'In Platz ' + activeSlot + ' legen';
          cardBtn.setAttribute('aria-label', name + ' in Platz ' + activeSlot + ' legen');
          cardBtn.removeAttribute('title');
        }
      }
    }

    function applyFilter() {
      var query = search ? search.value : '';
      var visible = filterCards(cardModels, { query: query, filter: filterState.filter, game: filterState.game });
      var visibleIds = {};
      visible.forEach(function (model) { visibleIds[model.id] = true; });
      var sorted = sortCards(cardModels, filterState.sort);
      var groups = Array.prototype.slice.call(section.querySelectorAll('[data-trophy-group]'));
      var totalVisible = 0;
      groups.forEach(function (group) {
        var groupModels = sorted.filter(function (model) { return model.groupEl === group; });
        var total = groupModels.length;
        var shown = 0;
        groupModels.forEach(function (model) {
          var show = !!visibleIds[model.id];
          model.el.hidden = !show;
          if (show) shown++;
          if (model.el.parentNode) model.el.parentNode.appendChild(model.el);
        });
        group.hidden = shown === 0;
        var count = group.querySelector('[data-trophy-group-count]');
        if (count) count.textContent = shown === total ? '(' + shown + ')' : '(' + shown + ' von ' + total + ')';
        totalVisible += shown;
      });
      if (emptyEl) emptyEl.hidden = totalVisible > 0;
    }

    function setStatus(message, isError) {
      statusEl.textContent = message || '';
      if (isError) statusEl.classList.add('is-error');
      else statusEl.classList.remove('is-error');
    }

    // Die Profil-Vorschau im Editor hört auf dieses Ereignis und zeigt die
    // aktuelle Auswahl sofort, auch vor dem Speichern.
    function notifyTrophyChange() {
      if (typeof CustomEvent !== 'function' || !section || typeof section.dispatchEvent !== 'function') return;
      section.dispatchEvent(new CustomEvent('nexus:trophy-change', { bubbles: true, detail: { slots: state.slice() } }));
    }

    function focusSlot(slot) {
      var slotBtn = slotButtons[slot];
      if (slotBtn && typeof slotBtn.focus === 'function') {
        try { slotBtn.focus(); } catch (e) {}
      }
    }

    function focusCardAction(id) {
      var card = section.querySelector('[data-trophy-card][data-id="' + id + '"]');
      var cardBtn = card ? card.querySelector('[data-trophy-card-action]') : null;
      if (cardBtn && !cardBtn.disabled && !cardBtn.hidden && typeof cardBtn.focus === 'function') {
        try { cardBtn.focus(); } catch (e) {}
      }
    }

    function renderPicker() {
      renderSlotStates();
      renderCards();
      if (activeSlot < 1) {
        picker.hidden = true;
        return;
      }
      picker.hidden = false;
      if (pickerTitle) pickerTitle.textContent = 'Erfolg für Platz ' + activeSlot + ' wählen';
    }

    function openSlot(slot) {
      if (!(slot >= 1 && slot <= maxSlots)) return;
      activeSlot = slot;
      renderPicker();
      applyFilter();
      if (pickerTitle && typeof pickerTitle.focus === 'function') {
        try { pickerTitle.focus(); } catch (e) {}
      }
    }

    function closePicker() {
      var lastSlot = activeSlot;
      activeSlot = 0;
      // Suche, Filter und Deep-Link-Parameter beim Schließen zurücksetzen.
      if (search) search.value = '';
      filterState.filter = 'all';
      filterState.game = '';
      filterState.sort = 'default';
      renderFilterControls();
      if (window.history && typeof window.history.replaceState === 'function'
          && window.location.search.indexOf('trophy_slot=') !== -1) {
        try {
          // Der Editor bleibt im Reiter „Vitrine“; nur der Platz-Parameter fällt weg.
          window.history.replaceState(null, '', window.location.pathname + '?edit=1&tab=vitrine' + window.location.hash);
        } catch (e) {}
      }
      renderPicker();
      applyFilter();
      if (lastSlot > 0) focusSlot(lastSlot);
    }

    function handleAction(action, trigger) {
      var result = applyAction(state, action, maxSlots);
      if (!result.ok) {
        setStatus(result.error || TEXT_INVALID, true);
        return;
      }
      var previous = state;
      var parts = String(action).split(':');
      var slotNum = parseInt(parts[1], 10);
      state = result.slots;
      renderSlots();
      renderHidden();
      renderCount();
      notifyTrophyChange();
      if (parts[0] === 'pick') {
        setStatus('In die Vitrine aufgenommen (Platz ' + slotNum + ').', false);
        closePicker();
        return;
      }
      setStatus('Aus der Vitrine entfernt.', false);
      renderPicker();
      applyFilter();
      var removedId = parseInt(trigger && trigger.getAttribute ? trigger.getAttribute('data-id') : '', 10);
      if (!(removedId > 0)) {
        for (var k = 0; k < LIMIT; k++) {
          if (previous[k] > 0 && state[k] !== previous[k]) removedId = previous[k];
        }
      }
      if (removedId > 0) focusCardAction(removedId);
    }

    section.addEventListener('click', function (event) {
      var target = event.target;
      if (!target || !target.closest) return;
      var slotLink = target.closest('[data-trophy-slot-open]');
      if (slotLink && section.contains(slotLink)) {
        event.preventDefault();
        openSlot(parseInt(slotLink.getAttribute('data-trophy-slot-open'), 10));
        return;
      }
      var filterBtn = target.closest('[data-trophy-filter]');
      if (filterBtn && section.contains(filterBtn)) {
        var nextFilter = filterBtn.getAttribute('data-trophy-filter') || 'all';
        filterState.filter = FILTERS.indexOf(nextFilter) !== -1 ? nextFilter : 'all';
        renderFilterControls();
        applyFilter();
        return;
      }
      var closeBtn = target.closest('[data-trophy-picker-close]');
      if (closeBtn && section.contains(closeBtn)) {
        event.preventDefault();
        closePicker();
        return;
      }
      var cardBtn = target.closest('[data-trophy-card-action]');
      if (cardBtn && section.contains(cardBtn)) {
        if (cardBtn.disabled || cardBtn.hidden) return;
        var action = cardBtn.value || '';
        if (!action) return;
        event.preventDefault();
        handleAction(action, cardBtn);
      }
    });

    section.addEventListener('keydown', function (event) {
      if (event.key === 'Escape' && activeSlot > 0) {
        event.preventDefault();
        closePicker();
      }
    });

    if (search) search.addEventListener('input', applyFilter);
    if (gameSelect) gameSelect.addEventListener('change', function () {
      filterState.game = gameSelect.value || '';
      applyFilter();
    });
    if (sortSelect) sortSelect.addEventListener('change', function () {
      filterState.sort = sortSelect.value || 'default';
      applyFilter();
    });

    renderSlots();
    renderHidden();
    renderCount();
    renderFilterControls();
    renderPicker();
    applyFilter();
  }

  if (typeof window !== 'undefined') {
    window.NexusTrophyPicker = {
      applyAction: applyAction,
      matches: matches,
      filterCards: filterCards,
      sortCards: sortCards,
      LIMIT: LIMIT
    };
  }
  if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
  }
})();
