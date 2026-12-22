/* NEXUS Arcade – Reiter im Profil-Editor
   ----------------------------------------------------------------------------
   Teilt den Profil-Editor in die Reiter „Look“, „Vitrine“ und „Konto“. Ein
   Klick oder die Pfeiltasten wechseln den Reiter ohne Neuladen, aktualisieren
   die URL (?edit=1&tab=…) und zeigen das gewählte Panel sofort an. Die Links
   der Reiter funktionieren auch ohne JavaScript als normale Seitenaufrufe. */
(function () {
  'use strict';

  var DEFAULT_TAB_KEYS = ['look', 'vitrine', 'konto'];
  var TAB_KEYS = DEFAULT_TAB_KEYS.slice();
  var state = { active: TAB_KEYS[0] };

  /** Reiterliste aus dem Markup (data-pe-tab-keys) übernehmen. */
  function configureTabKeys(value) {
    var keys = [];
    String(value == null ? '' : value).split(',').forEach(function (part) {
      var key = part.trim().toLowerCase();
      if (key && /^[a-z][a-z0-9_-]*$/.test(key) && keys.indexOf(key) === -1) keys.push(key);
    });
    if (keys.length) TAB_KEYS = keys;
    state.active = resolveTab(state.active);
    return TAB_KEYS.slice();
  }

  /** Gültiger Reiter-Schlüssel; alles andere fällt auf den ersten Reiter zurück. */
  function resolveTab(value) {
    var key = String(value == null ? '' : value).trim().toLowerCase();
    return TAB_KEYS.indexOf(key) !== -1 ? key : TAB_KEYS[0];
  }

  /** Nächster Reiter in Pfeilrichtung; an den Enden geht es im Kreis weiter. */
  function stepTab(current, direction) {
    var index = TAB_KEYS.indexOf(resolveTab(current));
    var step = Number(direction);
    if (!isFinite(step) || step === 0) return TAB_KEYS[index];
    step = step > 0 ? 1 : -1;
    return TAB_KEYS[(index + step + TAB_KEYS.length) % TAB_KEYS.length];
  }

  function stripHash(hash) {
    var id = String(hash == null ? '' : hash).replace(/^#/, '');
    try {
      id = decodeURIComponent(id);
    } catch (e) {}
    return id.trim();
  }

  /** Reiter, in dessen Panel das Sprungziel liegt; sonst null. */
  function tabFromHash(hash, mapping) {
    var id = stripHash(hash);
    if (!id || !mapping || typeof mapping !== 'object') return null;
    if (!Object.prototype.hasOwnProperty.call(mapping, id)) return null;
    var key = String(mapping[id] || '');
    return TAB_KEYS.indexOf(key) !== -1 ? key : null;
  }

  /** Editor-URL für einen Reiter, optional mit Sprungziel. */
  function editorUrl(tab, hash, pathname) {
    var key = resolveTab(tab);
    var suffix = hash == null ? '' : String(hash).trim();
    if (suffix && suffix.charAt(0) !== '#') suffix = '#' + suffix;
    var path = pathname || (typeof location !== 'undefined' && location.pathname ? location.pathname : 'profile.php');
    return path + '?edit=1&tab=' + key + suffix;
  }

  function findBox(el) {
    if (!el || !el.closest) return null;
    return el.closest('.profile-edit-box') || el.closest('.modal-box') || null;
  }

  /** Ordnet alle Element-IDs in den Panels ihrem Reiter zu. */
  function buildHashMap(panelRoot) {
    var map = {};
    var panels = panelRoot.querySelectorAll('[data-pe-panel]');
    Array.prototype.forEach.call(panels, function (panel) {
      var key = resolveTab(panel.getAttribute('data-pe-panel'));
      if (panel.id) map[panel.id] = key;
      Array.prototype.forEach.call(panel.querySelectorAll('[id]'), function (el) {
        if (el.id) map[el.id] = key;
      });
    });
    return map;
  }

  function applyTab(panelRoot, key, options) {
    options = options || {};
    var next = resolveTab(key);
    var tabs = panelRoot.querySelectorAll('[data-pe-tab]');
    var panels = panelRoot.querySelectorAll('[data-pe-panel]');
    Array.prototype.forEach.call(tabs, function (tab) {
      var isActive = tab.getAttribute('data-pe-tab') === next;
      tab.classList.toggle('is-active', isActive);
      tab.setAttribute('aria-selected', isActive ? 'true' : 'false');
      tab.setAttribute('tabindex', isActive ? '0' : '-1');
      if (isActive && options.focus) tab.focus();
    });
    Array.prototype.forEach.call(panels, function (panel) {
      panel.hidden = panel.getAttribute('data-pe-panel') !== next;
    });
    state.active = next;

    var box = findBox(panelRoot);
    if (options.scroll && box) box.scrollTop = 0;
    if (options.updateHash && typeof window !== 'undefined' && window.history && history.replaceState) {
      var hashTab = tabFromHash(window.location.hash, buildHashMap(panelRoot));
      var keepHash = hashTab === next;
      history.replaceState(null, '', editorUrl(next, keepHash ? window.location.hash : '', window.location.pathname));
    }
  }

  /** Scrollt im Dialog zum Sprungziel, unterhalb der oben stehen bleibenden Vorschau. */
  function scrollToHash(box, hash) {
    var target = document.getElementById(stripHash(hash));
    if (!target) return;
    if (box && box.contains(target)) {
      var targetRect = target.getBoundingClientRect();
      if (targetRect.height === 0 && targetRect.width === 0) return;
      var offset = 16;
      var preview = box.querySelector('.pe-preview-profile');
      if (preview) {
        var previewRect = preview.getBoundingClientRect();
        if (previewRect.height > 0) offset += previewRect.height;
      }
      var top = targetRect.top - box.getBoundingClientRect().top + box.scrollTop - offset;
      box.scrollTop = Math.max(0, top);
      if (preview) {
        // Feinjustieren, weil die klebende Vorschau nicht bei 0, sondern am Innenrand steht.
        var afterTarget = target.getBoundingClientRect();
        var afterPreview = preview.getBoundingClientRect();
        var afterBox = box.getBoundingClientRect();
        var diff = (afterPreview.bottom - afterBox.top + 16) - (afterTarget.top - afterBox.top);
        if (Math.abs(diff) > 1) {
          var maxScroll = Math.max(0, box.scrollHeight - box.clientHeight);
          box.scrollTop = Math.min(maxScroll, Math.max(0, box.scrollTop - diff));
        }
      }
    } else if (typeof target.scrollIntoView === 'function') {
      target.scrollIntoView();
    }
  }

  function init() {
    if (typeof document === 'undefined') return;
    var tablists = document.querySelectorAll('[data-pe-tabs]');
    if (!tablists.length) return;

    Array.prototype.forEach.call(tablists, function (tablist) {
      var keysAttr = tablist.getAttribute('data-pe-tab-keys');
      if (keysAttr) configureTabKeys(keysAttr);
      var panelRoot = tablist.parentNode && tablist.parentNode.nodeType === 1
        ? tablist.parentNode : (tablist.closest('.profile-edit-box') || document);
      var tabs = panelRoot.querySelectorAll('[data-pe-tab]');
      var panels = panelRoot.querySelectorAll('[data-pe-panel]');
      if (!tabs.length || !panels.length) return;

      var current = '';
      Array.prototype.forEach.call(tabs, function (tab) {
        if (!current && (tab.getAttribute('aria-selected') === 'true' || tab.classList.contains('is-active'))) {
          current = tab.getAttribute('data-pe-tab');
        }
      });
      current = resolveTab(current);
      state.active = current;

      // Ein Sprungziel kann in einem anderen Reiter liegen (z. B. #trophy-vitrine).
      var box = findBox(panelRoot);
      var hashTab = tabFromHash(window.location.hash, buildHashMap(panelRoot));
      if (hashTab) {
        applyTab(panelRoot, hashTab, { updateHash: hashTab !== current || !/[?&]tab=/.test(window.location.search) });
        scrollToHash(box, window.location.hash);
        // Der Browser springt beim Laden selbst zum Sprungziel und ignoriert
        // dabei die oben stehen bleibende Vorschau; danach korrigieren.
        var settle = function () { scrollToHash(box, window.location.hash); };
        if (document.readyState === 'complete') window.requestAnimationFrame(settle);
        else window.addEventListener('load', function () { window.requestAnimationFrame(settle); }, { once: true });
      } else {
        applyTab(panelRoot, current, { updateHash: false });
      }

      tablist.addEventListener('click', function (event) {
        var tab = event.target && event.target.closest ? event.target.closest('[data-pe-tab]') : null;
        if (!tab || !tablist.contains(tab)) return;
        if (event.defaultPrevented || (typeof event.button === 'number' && event.button !== 0)
            || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        applyTab(panelRoot, tab.getAttribute('data-pe-tab'), { updateHash: true, scroll: true });
      });

      tablist.addEventListener('keydown', function (event) {
        var tab = event.target && event.target.closest ? event.target.closest('[data-pe-tab]') : null;
        if (!tab || !tablist.contains(tab)) return;
        if (event.key === ' ' || event.key === 'Spacebar') {
          event.preventDefault();
          applyTab(panelRoot, tab.getAttribute('data-pe-tab'), { updateHash: true, scroll: true, focus: true });
          return;
        }
        var next = null;
        if (event.key === 'ArrowRight' || event.key === 'ArrowDown') next = stepTab(state.active, 1);
        else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') next = stepTab(state.active, -1);
        else if (event.key === 'Home') next = TAB_KEYS[0];
        else if (event.key === 'End') next = TAB_KEYS[TAB_KEYS.length - 1];
        if (!next) return;
        event.preventDefault();
        applyTab(panelRoot, next, { updateHash: true, scroll: true, focus: true });
      });
    });
  }

  if (typeof window !== 'undefined') {
    window.NexusProfileTabs = {
      resolveTab: resolveTab,
      stepTab: stepTab,
      tabFromHash: tabFromHash,
      editorUrl: editorUrl,
      configureTabKeys: configureTabKeys,
      tabKeys: function () { return TAB_KEYS.slice(); },
      active: function () { return state.active; }
    };
  }
  if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
  }
})();
