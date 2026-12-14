/**
 * NEXUS Arcade – Spiel-Einstellungen
 * ==================================
 * Öffnet das Popover neben dem Looks-Link und speichert Schnellstart sowie
 * „Animationen kürzen“ über Platform. Gäste nutzen localStorage.
 */
(function () {
  'use strict';

  const P = window.Platform;
  if (!P) return;

  const roots = Array.prototype.slice.call(document.querySelectorAll('[data-game-settings]'));
  if (!roots.length) return;

  const gameKey = P.gameKey || document.documentElement.getAttribute('data-game-key') || '';
  let openRoot = null;
  let opener = null;

  function parts(root) {
    return {
      button: root.querySelector('[data-game-settings-btn]'),
      panel: root.querySelector('.game-settings-panel'),
    };
  }

  function labelFor(value) {
    return 'Standard: ' + (value ? 'an' : 'aus');
  }

  function setStatus(root, text, isError) {
    const el = root.querySelector('.game-settings-status');
    if (!el) return;
    el.textContent = text || '';
    el.classList.toggle('is-error', !!isError);
  }

  function render(root) {
    if (!gameKey) return;
    root.querySelectorAll('[data-game-setting]').forEach(function (input) {
      const key = input.getAttribute('data-game-setting');
      input.checked = P.getGameSetting(gameKey, key);
    });
    root.querySelectorAll('[data-game-setting-state]').forEach(function (el) {
      const key = el.getAttribute('data-game-setting-state');
      el.textContent = labelFor(P.getGameSettingDefault(key));
    });
    root.querySelectorAll('[data-game-setting-reset]').forEach(function (button) {
      const key = button.getAttribute('data-game-setting-reset');
      button.hidden = P.getGameSettingOverride(gameKey, key) === null;
    });
  }

  function close(returnFocus) {
    if (!openRoot) return;
    const { button, panel } = parts(openRoot);
    if (panel) panel.hidden = true;
    if (button) button.setAttribute('aria-expanded', 'false');
    const root = openRoot;
    openRoot = null;
    if (returnFocus) {
      const target = opener || button;
      if (target && document.contains(target)) target.focus();
    }
    setStatus(root, '');
    opener = null;
  }

  function open(root) {
    const { button, panel } = parts(root);
    if (!panel || !button) return;
    if (openRoot && openRoot !== root) close(false);
    panel.hidden = false;
    button.setAttribute('aria-expanded', 'true');
    openRoot = root;
    opener = button;
    render(root);
    const first = panel.querySelector('input, button, a[href]');
    if (first && !first.hidden) first.focus();
  }

  async function save(root, key, value) {
    const input = root.querySelector('[data-game-setting="' + key + '"]');
    const reset = root.querySelector('[data-game-setting-reset="' + key + '"]');
    // Beim Umschalten ist der alte Wert das Gegenteil; beim Zurücksetzen bleibt
    // die Checkbox unverändert. Bei einem Fehler wird genau dieser Wert wieder
    // hergestellt.
    const restoreChecked = input ? (value === null ? input.checked : !input.checked) : null;
    if (input) input.disabled = true;
    if (reset) reset.disabled = true;
    setStatus(root, 'Speichere …');
    const res = await P.setGameSetting(gameKey, key, value);
    if (input) input.disabled = false;
    if (reset) reset.disabled = false;
    if (!res || !res.ok) {
      if (input && restoreChecked !== null) input.checked = restoreChecked;
      setStatus(root, (res && res.error) || 'Einstellung konnte nicht gespeichert werden.', true);
      return;
    }
    render(root);
    setStatus(root, value === null ? 'Standard wiederhergestellt.' : 'Gespeichert.');
  }

  roots.forEach(function (root) {
    const { button, panel } = parts(root);
    if (!button || !panel) return;

    render(root);

    button.addEventListener('click', function (e) {
      e.stopPropagation();
      if (openRoot === root) close(true);
      else open(root);
    });

    panel.addEventListener('change', function (e) {
      const input = e.target;
      if (!input || !input.getAttribute || !input.getAttribute('data-game-setting')) return;
      save(root, input.getAttribute('data-game-setting'), input.checked);
    });

    panel.addEventListener('click', function (e) {
      const reset = e.target.closest ? e.target.closest('[data-game-setting-reset]') : null;
      if (!reset) return;
      e.preventDefault();
      save(root, reset.getAttribute('data-game-setting-reset'), null);
    });
  });

  document.addEventListener('click', function (e) {
    if (!openRoot) return;
    if (openRoot.contains(e.target)) return;
    close(false);
  });

  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape' || !openRoot) return;
    e.preventDefault();
    close(true);
  });

  P.onGameSettingsChange(function () {
    roots.forEach(render);
  });
})();
