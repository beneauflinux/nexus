(function () {
  'use strict';

  var LIMIT = 3;
  var TEXT_FULL = 'Die Vitrine ist voll. Entferne zuerst einen Erfolg.';
  var TEXT_INVALID = 'Ungültige Aktion für die Trophäen-Vitrine.';

  function cleanIds(ids) {
    var out = [];
    if (!ids || !ids.length) return out;
    for (var i = 0; i < ids.length; i++) {
      var n = parseInt(ids[i], 10);
      if (!isNaN(n) && n > 0) out.push(n);
    }
    return out;
  }

  /**
   * Wendet eine Aktion auf die geordnete ID-Liste an.
   * Gleiche Regeln und Texte wie trophy_showcase_apply_action() in PHP.
   */
  function applyAction(ids, action) {
    var current = cleanIds(ids).slice();
    function fail(message) { return { ok: false, ids: current, error: message }; }
    var parts = String(action || '').trim().split(':');
    var kind = parts[0] || '';
    if (kind === 'pick' || kind === 'remove') {
      if (parts.length !== 2 || !/^\d+$/.test(parts[1])) return fail(TEXT_INVALID);
      var id = parseInt(parts[1], 10);
      if (!(id > 0)) return fail(TEXT_INVALID);
      var index = current.indexOf(id);
      if (kind === 'pick') {
        if (index !== -1) return fail('Dieser Erfolg steht bereits in deiner Vitrine.');
        if (current.length >= LIMIT) return fail(TEXT_FULL);
        current.push(id);
        return { ok: true, ids: current, error: '' };
      }
      if (index === -1) return fail('Dieser Erfolg steht nicht in deiner Vitrine.');
      current.splice(index, 1);
      return { ok: true, ids: current, error: '' };
    }
    if (kind === 'move') {
      if (parts.length !== 3 || !/^\d+$/.test(parts[1]) || (parts[2] !== 'left' && parts[2] !== 'right')) {
        return fail(TEXT_INVALID);
      }
      var slot = parseInt(parts[1], 10);
      if (slot < 1 || slot > LIMIT) return fail(TEXT_INVALID);
      var from = slot - 1;
      var to = parts[2] === 'left' ? from - 1 : from + 1;
      if (from >= current.length || to < 0 || to >= current.length) {
        return { ok: true, ids: current, error: '' };
      }
      var swap = current[from];
      current[from] = current[to];
      current[to] = swap;
      return { ok: true, ids: current, error: '' };
    }
    return fail(TEXT_INVALID);
  }

  function matches(text, query) {
    var q = String(query || '').trim().toLowerCase();
    if (q === '') return true;
    return String(text || '').toLowerCase().indexOf(q) !== -1;
  }

  function init() {
    var section = document.getElementById('trophy-vitrine');
    var form = document.getElementById('trophy-vitrine-form');
    if (!section || !form) return;
    var slotsList = document.getElementById('trophy-vitrine-slots');
    var statusEl = document.getElementById('trophy-vitrine-status');
    var countEl = document.getElementById('trophy-vitrine-count');
    var search = section.querySelector('[data-trophy-search]');
    var emptyEl = document.getElementById('trophy-picker-empty');
    var hiddenInputs = form.querySelectorAll('[data-trophy-hidden]');
    var cards = Array.prototype.slice.call(section.querySelectorAll('[data-trophy-card]'));
    if (!slotsList || !statusEl || !hiddenInputs.length || !cards.length) return;

    var items = {};
    cards.forEach(function (card) {
      var id = parseInt(card.getAttribute('data-id'), 10);
      if (!(id > 0)) return;
      items[id] = {
        id: id,
        name: card.getAttribute('data-name') || '',
        icon: card.getAttribute('data-icon') || '',
        game: card.getAttribute('data-game') || '',
        date: card.getAttribute('data-date') || '',
        desc: card.getAttribute('data-desc') || '',
        rarity: card.getAttribute('data-rarity') || '',
        rare: card.getAttribute('data-rare') === '1'
      };
    });

    var state = [];
    for (var h = 0; h < hiddenInputs.length; h++) {
      var value = parseInt(hiddenInputs[h].value, 10);
      if (value > 0 && state.indexOf(value) === -1 && items[value]) state.push(value);
    }
    if (state.length > LIMIT) state = state.slice(0, LIMIT);

    function el(tag, className, text) {
      var node = document.createElement(tag);
      if (className) node.className = className;
      if (text !== undefined && text !== null) node.textContent = String(text);
      return node;
    }

    function renderSlots() {
      while (slotsList.firstChild) slotsList.removeChild(slotsList.firstChild);
      for (var i = 0; i < LIMIT; i++) {
        var li = el('li', 'pe-trophy-slot');
        li.setAttribute('data-slot', String(i + 1));
        var item = state[i] && items[state[i]] ? items[state[i]] : null;
        if (!item) {
          var empty = el('div', 'pe-trophy-slot-empty');
          empty.appendChild(el('strong', '', 'Platz ' + (i + 1)));
          empty.appendChild(el('span', '', 'frei'));
          li.appendChild(empty);
          slotsList.appendChild(li);
          continue;
        }
        var tile = el('div', 'pe-trophy-slot-tile');
        var emblem = el('span', 'trophy-emblem', item.icon || '🏆');
        emblem.setAttribute('aria-hidden', 'true');
        tile.appendChild(emblem);
        var textWrap = el('span', 'trophy-text');
        textWrap.appendChild(el('strong', 'trophy-name', item.name));
        textWrap.appendChild(el('span', 'trophy-game', item.game + (item.date ? ' · ' + item.date : '')));
        textWrap.appendChild(el('span', 'pe-trophy-slot-desc', item.desc));
        if (item.rarity) {
          var rarityEl = el('span', 'pe-trophy-slot-rarity', item.rarity);
          if (item.rare) {
            rarityEl.appendChild(document.createTextNode(' · '));
            rarityEl.appendChild(el('span', 'pe-trophy-rare-text', 'Selten'));
          }
          textWrap.appendChild(rarityEl);
        }
        tile.appendChild(textWrap);
        li.appendChild(tile);

        var actions = el('div', 'pe-trophy-slot-actions');
        var left = el('button', 'btn btn-ghost btn-sm', '←');
        left.type = 'submit';
        left.name = 'trophy_action';
        left.value = 'move:' + (i + 1) + ':left';
        left.setAttribute('data-trophy-move', 'left');
        left.setAttribute('aria-label', item.name + ' nach links verschieben');
        left.disabled = i === 0;
        actions.appendChild(left);
        var right = el('button', 'btn btn-ghost btn-sm', '→');
        right.type = 'submit';
        right.name = 'trophy_action';
        right.value = 'move:' + (i + 1) + ':right';
        right.setAttribute('data-trophy-move', 'right');
        right.setAttribute('aria-label', item.name + ' nach rechts verschieben');
        right.disabled = i >= state.length - 1;
        actions.appendChild(right);
        var remove = el('button', 'btn btn-ghost btn-sm', 'Entfernen');
        remove.type = 'submit';
        remove.name = 'trophy_action';
        remove.value = 'remove:' + item.id;
        remove.setAttribute('data-trophy-pick', 'remove');
        remove.setAttribute('data-id', String(item.id));
        remove.setAttribute('aria-label', item.name + ' aus der Vitrine entfernen');
        actions.appendChild(remove);
        li.appendChild(actions);
        slotsList.appendChild(li);
      }
    }

    function renderHidden() {
      for (var i = 0; i < hiddenInputs.length; i++) {
        hiddenInputs[i].value = String(state[i] || 0);
      }
    }

    function renderCards() {
      var full = state.length >= LIMIT;
      for (var c = 0; c < cards.length; c++) {
        var card = cards[c];
        var id = parseInt(card.getAttribute('data-id'), 10);
        var pos = state.indexOf(id) + 1;
        card.classList.toggle('is-picked', pos > 0);
        var badge = card.querySelector('[data-trophy-badge]');
        var badgeText = card.querySelector('[data-trophy-badge-text]');
        if (badge) badge.hidden = pos === 0;
        if (badgeText) badgeText.textContent = pos > 0 ? 'Platz ' + pos + ' in der Vitrine' : '';
        var addBtn = card.querySelector('[data-trophy-pick="add"]');
        var removeBtn = card.querySelector('[data-trophy-pick="remove"]');
        if (addBtn) {
          addBtn.hidden = pos > 0;
          addBtn.disabled = pos === 0 && full;
          if (addBtn.disabled) addBtn.setAttribute('title', TEXT_FULL);
          else addBtn.removeAttribute('title');
        }
        if (removeBtn) removeBtn.hidden = pos === 0;
      }
      if (countEl) countEl.textContent = state.length + ' von ' + LIMIT + ' Plätzen belegt';
    }

    function setStatus(message, isError) {
      statusEl.textContent = message || '';
      if (isError) statusEl.classList.add('is-error');
      else statusEl.classList.remove('is-error');
    }

    function refocus(action) {
      var parts = String(action || '').split(':');
      var target = null;
      if (parts[0] === 'pick' || parts[0] === 'remove') {
        var id = parseInt(parts[1], 10);
        var card = section.querySelector('[data-trophy-card][data-id="' + id + '"]');
        if (card) target = card.querySelector(parts[0] === 'pick' ? '[data-trophy-pick="remove"]' : '[data-trophy-pick="add"]');
      } else if (parts[0] === 'move') {
        var slot = parseInt(parts[1], 10);
        var newIndex = (slot - 1) + (parts[2] === 'left' ? -1 : 1);
        var li = slotsList.children[newIndex];
        if (li) {
          target = li.querySelector('[data-trophy-move="' + parts[2] + '"]:not([disabled])')
            || li.querySelector('button:not([disabled])');
        }
      }
      if (target && !target.disabled && typeof target.focus === 'function') {
        try { target.focus(); } catch (e) {}
      }
    }

    function handleAction(action) {
      var result = applyAction(state, action);
      if (!result.ok) {
        setStatus(result.error || TEXT_INVALID, true);
        return;
      }
      state = result.ids;
      renderSlots();
      renderHidden();
      renderCards();
      var parts = String(action).split(':');
      var message = '';
      if (parts[0] === 'pick') {
        message = 'In die Vitrine aufgenommen (Platz ' + (state.indexOf(parseInt(parts[1], 10)) + 1) + ').';
      } else if (parts[0] === 'remove') {
        message = 'Aus der Vitrine entfernt.';
      } else if (parts[0] === 'move') {
        message = 'Reihenfolge geändert.';
      }
      setStatus(message, false);
      refocus(action);
    }

    section.addEventListener('click', function (event) {
      var target = event.target;
      var btn = target && target.closest ? target.closest('[data-trophy-move], [data-trophy-pick]') : null;
      if (!btn || !section.contains(btn) || btn.disabled) return;
      var action = '';
      if (btn.hasAttribute('data-trophy-move')) {
        var li = btn.closest('.pe-trophy-slot');
        var slotNum = li ? parseInt(li.getAttribute('data-slot'), 10) : 0;
        if (slotNum > 0) action = 'move:' + slotNum + ':' + btn.getAttribute('data-trophy-move');
      } else {
        var pickId = parseInt(btn.getAttribute('data-id'), 10);
        if (pickId > 0) action = (btn.getAttribute('data-trophy-pick') === 'remove' ? 'remove:' : 'pick:') + pickId;
      }
      if (!action) return;
      event.preventDefault();
      handleAction(action);
    });

    if (search) {
      search.removeAttribute('hidden');
      var applyFilter = function () {
        var query = search.value;
        var totalVisible = 0;
        var groups = Array.prototype.slice.call(section.querySelectorAll('[data-trophy-group]'));
        groups.forEach(function (group) {
          var groupCards = Array.prototype.slice.call(group.querySelectorAll('[data-trophy-card]'));
          var visible = 0;
          groupCards.forEach(function (card) {
            var show = matches(card.getAttribute('data-search') || '', query);
            card.hidden = !show;
            if (show) visible++;
          });
          group.hidden = visible === 0;
          var count = group.querySelector('[data-trophy-group-count]');
          if (count) count.textContent = visible === groupCards.length ? '(' + visible + ')' : '(' + visible + ' von ' + groupCards.length + ')';
          totalVisible += visible;
        });
        if (emptyEl) emptyEl.hidden = totalVisible > 0;
      };
      search.addEventListener('input', applyFilter);
      applyFilter();
    }
  }

  if (typeof window !== 'undefined') {
    window.NexusTrophyPicker = { applyAction: applyAction, matches: matches, LIMIT: LIMIT };
  }
  if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
  }
})();
