/**
 * NEXUS Arcade – Zentrale Plattform-Schnittstelle
 * =================================================
 * Wird von header.php eingebunden und stellt allen Spielen bereit:
 *
 *   Platform.user            → eingeloggter Benutzer (oder null = Gast)
 *   Platform.isGuest
 *   Platform.autostart       → true = Runden automatisch, false = Start-Gate, null = Gast/Altbestand
 *   Platform.startGate(callback, {daily}) → Startet direkt oder nach Klick auf das Gate
 *   Platform.hideStartGate()
 *   Platform.startSession(gameKey, difficulty)  → Token | null
 *   Platform.submitResult(token, result)        → {points, xp, level, ...} | null
 *   Platform.saveGame(gameKey, state)           → Promise<boolean>
 *   Platform.loadGame(gameKey)                  → state | null
 *   Platform.clearSave(gameKey)
 *   Platform.toast(message, type)
 *   Platform.confirm(message, opts)             → Promise<boolean>
 *   Platform.formatTime(seconds)
 *   Platform.formatRemaining(seconds)  → "4 Tagen 6 Std." für Fristen
 */
(function () {
  'use strict';

  const userEl = document.getElementById('platform-user');
  let user = null;
  try {
    user = userEl && userEl.textContent ? JSON.parse(userEl.textContent) : null;
  } catch (e) { user = null; }

  const Platform = {
    user: user,
    isGuest: !user,
    autostart: user && typeof user.autostart === 'boolean' ? user.autostart : null,
    // Direktlink auf eine laufende 1v1-Partie: KI-Start nur vormerken.
    directMatch: !!user && parseInt(new URLSearchParams(window.location.search).get('match') || '', 10) > 0,
    apiBase: (document.querySelector('meta[name="api-base"]') || {}).content || '/api',
  };

  // ---------------------------------------------------------------- Ruhiger Modus (Komfort, Gäste lokal)

  const CALM_STORAGE_KEY = 'nexus_calm_mode_v1';

  function readStoredCalmMode() {
    try { return localStorage.getItem(CALM_STORAGE_KEY) === '1'; } catch (e) { return false; }
  }

  function syncCalmToggles() {
    const on = document.documentElement.classList.contains('calm-mode');
    const buttons = document.querySelectorAll('[data-calm-toggle]');
    for (let i = 0; i < buttons.length; i++) {
      buttons[i].setAttribute('aria-pressed', on ? 'true' : 'false');
    }
  }

  if (Platform.isGuest) {
    document.documentElement.classList.toggle('calm-mode', readStoredCalmMode());
  }

  Platform.calmMode = function () {
    if (Platform.isGuest) return readStoredCalmMode();
    return document.documentElement.classList.contains('calm-mode');
  };

  Platform.setCalmMode = function (on) {
    if (!Platform.isGuest) return false;
    const value = !!on;
    try {
      if (value) localStorage.setItem(CALM_STORAGE_KEY, '1');
      else localStorage.removeItem(CALM_STORAGE_KEY);
    } catch (e) {
      return false;
    }
    document.documentElement.classList.toggle('calm-mode', value);
    syncCalmToggles();
    return true;
  };

  function bindCalmToggles() {
    syncCalmToggles();
    const buttons = document.querySelectorAll('[data-calm-toggle]');
    for (let i = 0; i < buttons.length; i++) {
      buttons[i].addEventListener('click', function () {
        Platform.setCalmMode(!Platform.calmMode());
      });
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bindCalmToggles);
  } else {
    bindCalmToggles();
  }

  window.addEventListener('storage', function (e) {
    if (e.key !== CALM_STORAGE_KEY || !Platform.isGuest) return;
    document.documentElement.classList.toggle('calm-mode', readStoredCalmMode());
    syncCalmToggles();
  });

  /** Start-Gate der aktuellen Spielseite (falls vorhanden). */
  function startGateEl() {
    return document.querySelector('[data-game-start-gate]');
  }

  /** Gate ausblenden, sobald eine Runde über einen anderen Weg beginnt. */
  Platform.hideStartGate = function () {
    const gate = startGateEl();
    if (gate) gate.hidden = true;
  };

  /**
   * Neue Solo-Runde starten. Bei aktivierter Manuell-Einstellung, einer
   * Tages-Challenge oder `defer` (Direktlink auf eine 1v1-Partie) wartet der
   * Start auf den Button im Gate.
   */
  Platform.startGate = function (callback, opts) {
    const gate = startGateEl();
    if (!gate) {
      callback();
      return;
    }

    const daily = !!(opts && opts.daily);
    const defer = !!(opts && opts.defer);
    if (!defer && Platform.autostart !== false && !daily) {
      gate.hidden = true;
      callback();
      return;
    }

    const title = gate.querySelector('[data-game-start-title]');
    const text = gate.querySelector('[data-game-start-text]');
    const btn = gate.querySelector('[data-game-start]');
    if (!btn) {
      callback();
      return;
    }

    if (daily) {
      if (title) title.textContent = 'Tages-Challenge starten';
      if (text) text.textContent = 'Ein Versuch pro Tag – starte die Challenge bewusst.';
      btn.textContent = 'Tages-Challenge starten';
    }

    btn.onclick = function () {
      btn.disabled = true;
      gate.hidden = true;
      callback();
    };
    gate.hidden = false;
  };

  /** Absolute URL innerhalb der Plattform (funktioniert auch in Unterverzeichnissen). */
  Platform.url = function (path) {
    return Platform.apiBase.replace(/\/api\/?$/, '') + '/' + String(path || '').replace(/^\/+/, '');
  };

  /**
   * Gewünschte Schwierigkeit aus der URL (?difficulty=hard).
   * Die Rangliste verlinkt "Jetzt spielen" mit der gewählten Stufe; unbekannte
   * oder nicht erlaubte Werte fallen auf den Standard zurück.
   */
  Platform.difficultyFromUrl = function (allowed, fallback) {
    const valid = Array.isArray(allowed) ? allowed : [];
    let wanted = '';
    try {
      wanted = String(new URLSearchParams(window.location.search).get('difficulty') || '').toLowerCase();
    } catch (e) { wanted = ''; }
    return valid.indexOf(wanted) !== -1 ? wanted : fallback;
  };

  // ---------------------------------------------------------------- fetch helper

  async function api(path, data, method) {
    const opts = {
      method: method || (data ? 'POST' : 'GET'),
      headers: { 'X-CSRF-Token': getCsrf(), 'X-Requested-With': 'fetch' },
      credentials: 'same-origin',
    };
    if (data) {
      opts.headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(data);
    }
    let res;
    try {
      res = await fetch(Platform.apiBase + path, opts);
    } catch (e) {
      return { ok: false, error: 'Netzwerkfehler – bist du online?' };
    }
    let json;
    try {
      json = await res.json();
    } catch (e) {
      return { ok: false, error: 'Ungültige Server-Antwort (HTTP ' + res.status + ')' };
    }
    return json;
  }

  function getCsrf() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.content : '';
  }

  // ---------------------------------------------------------------- Sessions & Punkte

  /** Direkter POST an die API (mit CSRF). Für gelegentliche Aktionen außerhalb der Spiele. */
  Platform.post = async function (path, data) {
    return api(path, data);
  };

  /** Direkter GET an die API (mit CSRF-Header, ohne Body). */
  Platform.get = async function (path) {
    return api(path, null);
  };

  // ---------------------------------------------------------------- Spiele-Einstellungen

  const SETTINGS_STORAGE_KEY = 'nexus_game_settings_v1';
  const GAME_SETTING_KEYS = ['quick_start', 'reduce_motion'];
  const currentGameKey = document.documentElement.getAttribute('data-game-key') || '';
  const settingsListeners = [];
  let settingsDefaults = { quick_start: false, reduce_motion: false };
  let settingsOverrides = {};

  function normalizeSetting(value) {
    if (value === true || value === 1 || value === '1') return true;
    if (value === false || value === 0 || value === '0') return false;
    return null;
  }

  function readStoredSettings() {
    try {
      const parsed = JSON.parse(localStorage.getItem(SETTINGS_STORAGE_KEY) || '{}');
      if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) return {};
      const out = {};
      Object.keys(parsed).forEach(function (gameKey) {
        const row = parsed[gameKey];
        if (!row || typeof row !== 'object') return;
        const clean = {};
        GAME_SETTING_KEYS.forEach(function (key) {
          const value = normalizeSetting(row[key]);
          if (value !== null) clean[key] = value;
        });
        if (Object.keys(clean).length) out[gameKey] = clean;
      });
      return out;
    } catch (e) {
      return {};
    }
  }

  function applySettingsPayload(payload) {
    if (payload && payload.defaults && typeof payload.defaults === 'object') {
      GAME_SETTING_KEYS.forEach(function (key) {
        settingsDefaults[key] = !!payload.defaults[key];
      });
    }
    if (payload && payload.overrides && typeof payload.overrides === 'object') {
      const clean = {};
      Object.keys(payload.overrides).forEach(function (gameKey) {
        const row = payload.overrides[gameKey];
        if (!row || typeof row !== 'object') return;
        const own = {};
        GAME_SETTING_KEYS.forEach(function (key) {
          const value = normalizeSetting(row[key]);
          if (value !== null) own[key] = value;
        });
        if (Object.keys(own).length) clean[gameKey] = own;
      });
      settingsOverrides = clean;
    }
  }

  if (user && user.gameSettings && typeof user.gameSettings === 'object') {
    applySettingsPayload(user.gameSettings);
  } else if (!user) {
    settingsOverrides = readStoredSettings();
  }

  Platform.gameKey = currentGameKey;

  Platform.gameSettingsDefaults = function () {
    return Object.assign({}, settingsDefaults);
  };

  Platform.getGameSettingDefault = function (key) {
    return !!(settingsDefaults[key] || false);
  };

  Platform.getGameSettingOverride = function (gameKey, key) {
    if (!gameKey || !gameKey.length || GAME_SETTING_KEYS.indexOf(key) === -1) return null;
    const row = settingsOverrides[gameKey];
    if (!row || !Object.prototype.hasOwnProperty.call(row, key)) return null;
    return normalizeSetting(row[key]);
  };

  Platform.getGameSetting = function (gameKey, key) {
    if (!gameKey || !gameKey.length || GAME_SETTING_KEYS.indexOf(key) === -1) return false;
    const own = Platform.getGameSettingOverride(gameKey, key);
    return own === null ? Platform.getGameSettingDefault(key) : own;
  };

  Platform.quickStart = function (gameKey) {
    return Platform.getGameSetting(gameKey || Platform.gameKey, 'quick_start');
  };

  Platform.reduceMotion = function (gameKey) {
    return Platform.getGameSetting(gameKey || Platform.gameKey, 'reduce_motion');
  };

  /** Kurze Wartezeit, wenn „Animationen kürzen“ aktiv ist. */
  Platform.motionMs = function (gameKey, normalMs, reducedMs) {
    const normal = Math.max(0, Number(normalMs) || 0);
    if (!Platform.reduceMotion(gameKey)) return normal;
    const reduced = reducedMs === undefined || reducedMs === null
      ? Math.min(120, Math.round(normal * 0.25))
      : Math.max(0, Number(reducedMs) || 0);
    return Math.min(normal, reduced);
  };

  function applyMotionClass() {
    const on = !!Platform.gameKey && Platform.reduceMotion(Platform.gameKey);
    document.documentElement.classList.toggle('reduce-motion', on);
  }

  function emitSettingsChange() {
    const detail = {
      gameKey: Platform.gameKey,
      defaults: Platform.gameSettingsDefaults(),
    };
    settingsListeners.forEach(function (fn) {
      try { fn(detail); } catch (e) { /* Listener-Fehler nicht weiterwerfen */ }
    });
  }

  Platform.onGameSettingsChange = function (fn) {
    if (typeof fn === 'function') settingsListeners.push(fn);
  };

  /**
   * Eine Einstellung für ein Spiel setzen. `null` entfernt die Ausnahme.
   * Gäste speichern lokal, angemeldete Konten über die API.
   */
  Platform.setGameSetting = async function (gameKey, key, value) {
    gameKey = String(gameKey || '').trim();
    if (!/^[a-z0-9-]{1,40}$/.test(gameKey)) {
      return { ok: false, error: 'Unbekanntes Spiel.' };
    }
    if (GAME_SETTING_KEYS.indexOf(key) === -1) {
      return { ok: false, error: 'Unbekannte Einstellung.' };
    }
    const normalized = value === null ? null : normalizeSetting(value);
    if (value !== null && normalized === null) {
      return { ok: false, error: 'Ungültiger Wert.' };
    }

    if (Platform.isGuest) {
      const all = readStoredSettings();
      const own = all[gameKey] || {};
      if (normalized === null) delete own[key];
      else own[key] = normalized;
      if (Object.keys(own).length) all[gameKey] = own;
      else delete all[gameKey];
      try {
        localStorage.setItem(SETTINGS_STORAGE_KEY, JSON.stringify(all));
      } catch (e) {
        return { ok: false, error: 'Einstellung konnte nicht gespeichert werden.' };
      }
      settingsOverrides = all;
      applyMotionClass();
      emitSettingsChange();
      return {
        ok: true,
        defaults: Platform.gameSettingsDefaults(),
        override: normalized,
        effective: normalized === null ? Platform.getGameSettingDefault(key) : normalized,
      };
    }

    const payload = { game_key: gameKey };
    payload[key] = normalized;
    const res = await api('/game-settings.php', payload);
    if (!res || !res.ok) {
      return { ok: false, error: (res && res.error) || 'Einstellung konnte nicht gespeichert werden.' };
    }
    if (res.defaults) applySettingsPayload({ defaults: res.defaults });
    if (res.overrides) {
      const own = {};
      GAME_SETTING_KEYS.forEach(function (settingKey) {
        const settingValue = normalizeSetting(res.overrides[settingKey]);
        if (settingValue !== null) own[settingKey] = settingValue;
      });
      if (Object.keys(own).length) settingsOverrides[gameKey] = own;
      else delete settingsOverrides[gameKey];
    }
    applyMotionClass();
    emitSettingsChange();
    return res;
  };

  applyMotionClass();

  window.addEventListener('storage', function (e) {
    if (e.key !== SETTINGS_STORAGE_KEY || !Platform.isGuest) return;
    settingsOverrides = readStoredSettings();
    applyMotionClass();
    emitSettingsChange();
  });

  /**
   * Spielsession starten. Gibt Token zurück oder null (Gast / Fehler).
   * extra: zusätzliche Server-Angaben (z. B. bot_elo + time_control bei Schach).
   */
  Platform.startSession = async function (gameKey, difficulty, extra) {
    Platform.lastSessionError = '';
    if (Platform.isGuest) return null;
    const payload = Object.assign({ game_key: gameKey, difficulty: difficulty }, extra || {});
    const res = await api('/start-game.php', payload);
    if (!res.ok) {
      Platform.lastSessionError = res.error || 'Spielsitzung konnte nicht gestartet werden.';
      Platform.toast(Platform.lastSessionError, 'error');
      return null;
    }
    return res.token;
  };

  /** Ergebnis einreichen. Zeigt automatisch Toasts. Gibt awarded-Objekt oder null zurück. */
  Platform.submitResult = async function (token, result) {
    Platform.lastSubmitError = '';
    if (!token) return null;
    const res = await api('/submit-score.php', { token: token, result: result });
    if (!res.ok) {
      Platform.lastSubmitError = res.error || 'Punkte konnten nicht gespeichert werden.';
      Platform.toast(Platform.lastSubmitError, 'error');
      return null;
    }
    const a = res;
    if (a.points > 0) {
      Platform.toast('+' + a.points + ' Punkte  ·  +' + a.xp + ' XP', 'success');
    }
    const record = a.record && typeof a.record === 'object' ? a.record : null;
    const structuredPersonal = !!record && Number(record.personal_bonus) > 0;
    if (a.personal_best && !structuredPersonal) {
      Platform.toast('Neuer persönlicher Rekord!', 'achievement');
    }
    if (record && record.world) {
      Platform.toast('Allzeit-Rekord! +' + Number(record.world_bonus) + ' Bonuspunkte', 'achievement');
    }
    if (a.level_up) {
      Platform.toast('Level-Up! Du bist jetzt Level ' + a.level + '!', 'achievement');
    }
    (a.achievements || []).forEach(function (ach, i) {
      setTimeout(function () {
        Platform.toast('Achievement freigeschaltet: ' + ach.name, 'achievement');
      }, 600 + i * 700);
    });
    return a;
  };

  // ---------------------------------------------------------------- Spielstände

  /**
   * Spielstand speichern.
   * Eingeloggte User: zentral in MySQL. Gäste: localStorage (Fallback).
   */
  Platform.saveGame = async function (gameKey, state) {
    const json = JSON.stringify(state);
    if (Platform.isGuest) {
      try { localStorage.setItem('nxs_save_' + gameKey, json); return true; } catch (e) { return false; }
    }
    const res = await api('/save-game.php', { game_key: gameKey, state: state });
    return !!res.ok;
  };

  /** Spielstand laden (MySQL bei Login, sonst localStorage). */
  Platform.loadGame = async function (gameKey) {
    if (Platform.isGuest) {
      try {
        const raw = localStorage.getItem('nxs_save_' + gameKey);
        return raw ? JSON.parse(raw) : null;
      } catch (e) { return null; }
    }
    const res = await api('/load-game.php?game_key=' + encodeURIComponent(gameKey));
    if (!res.ok) return null;
    return res.state || null;
  };

  /** Gespeicherten Spielstand löschen (z.B. nach "Neu starten"). */
  Platform.clearSave = async function (gameKey) {
    if (Platform.isGuest) {
      try { localStorage.removeItem('nxs_save_' + gameKey); } catch (e) {}
      return true;
    }
    const res = await api('/save-game.php', { action: 'delete', game_key: gameKey });
    return !!res.ok;
  };

  // ---------------------------------------------------------------- UI: Toasts

  function ensureToastContainer() {
    let c = document.getElementById('platform-toasts');
    if (!c) {
      c = document.createElement('div');
      c.id = 'platform-toasts';
      c.className = 'toast-container';
      document.body.appendChild(c);
    }
    return c;
  }

  Platform.toast = function (message, type) {
    type = type || 'info';
    const container = ensureToastContainer();
    const el = document.createElement('div');
    el.className = 'toast toast-' + type;
    el.setAttribute('role', 'status');
    el.innerHTML = message; // nur mit Plattform-eigenen, kontrollierten Texten verwenden
    container.appendChild(el);
    requestAnimationFrame(function () { el.classList.add('show'); });
    setTimeout(function () {
      el.classList.remove('show');
      setTimeout(function () { el.remove(); }, 400);
    }, type === 'achievement' ? 4200 : 3000);
  };

  // ---------------------------------------------------------------- UI: Modal

  function buildModal() {
    let m = document.getElementById('platform-modal');
    if (m) return m;
    m = document.createElement('div');
    m.id = 'platform-modal';
    m.className = 'modal-backdrop';
    m.innerHTML =
      '<div class="modal-box" role="dialog" aria-modal="true" aria-labelledby="platform-modal-title">' +
      '  <div class="modal-content"></div>' +
      '  <div class="modal-actions"></div>' +
      '</div>';
    document.body.appendChild(m);
    return m;
  }

  /**
   * Bestätigungs-Dialog. resolve(true) bei Bestätigen, false bei Abbrechen.
   * opts: { title, okLabel, cancelLabel, danger, html (freier Inhalt) }
   */
  Platform.confirm = function (message, opts) {
    opts = opts || {};
    return new Promise(function (resolve) {
      const m = buildModal();
      const previousFocus = document.activeElement;
      const inerted = [];
      const content = m.querySelector('.modal-content');
      const actions = m.querySelector('.modal-actions');
      const title = opts.title || 'Bestätigen';
      content.innerHTML = '<h3 id="platform-modal-title">' + escapeHtml(title) + '</h3>' +
        (opts.html ? '<div class="modal-html">' + opts.html + '</div>'
                   : '<p>' + escapeHtml(message) + '</p>');
      actions.innerHTML = '';

      const ok = document.createElement('button');
      ok.className = 'btn btn-primary' + (opts.danger ? ' btn-danger' : '');
      ok.textContent = opts.okLabel || opts.ok || 'Bestätigen';
      const cancel = document.createElement('button');
      cancel.className = 'btn btn-ghost';
      cancel.textContent = opts.cancelLabel || opts.cancel || 'Abbrechen';

      actions.appendChild(cancel);
      actions.appendChild(ok);

      function setBackgroundInert(on) {
        if (on) {
          Array.prototype.forEach.call(document.body.children, function (el) {
            if (el !== m && el instanceof HTMLElement && !el.inert) {
              el.inert = true;
              inerted.push(el);
            }
          });
          return;
        }
        inerted.forEach(function (el) { el.inert = false; });
        inerted.length = 0;
      }

      function focusable() {
        return Array.prototype.slice.call(
          m.querySelectorAll('button, a[href], [tabindex]:not([tabindex="-1"])')
        ).filter(function (el) { return !el.disabled; });
      }

      function close(result) {
        m.classList.remove('open');
        document.removeEventListener('keydown', onKey);
        setBackgroundInert(false);
        setTimeout(function () { m.remove(); }, 200);
        if (previousFocus && document.contains(previousFocus) && !previousFocus.disabled) {
          previousFocus.focus();
        }
        resolve(result);
      }

      function onKey(e) {
        if (e.key === 'Escape') { close(false); return; }
        if (e.key !== 'Tab') return;
        const items = focusable();
        if (!items.length) { e.preventDefault(); return; }
        const first = items[0];
        const last = items[items.length - 1];
        const active = document.activeElement;
        if (e.shiftKey) {
          if (active === first || !m.contains(active)) {
            e.preventDefault();
            last.focus();
          }
        } else if (active === last || !m.contains(active)) {
          e.preventDefault();
          first.focus();
        }
      }

      ok.addEventListener('click', function () { close(true); });
      cancel.addEventListener('click', function () { close(false); });
      m.addEventListener('click', function (e) { if (e.target === m) close(false); });
      document.addEventListener('keydown', onKey);

      setBackgroundInert(true);
      // Sofort öffnen: requestAnimationFrame kann in einem inaktiven Tab
      // ausgesetzt sein, sodass der Dialog sonst unsichtbar hängen bliebe.
      m.classList.add('open');
      setTimeout(function () {
        if (m.classList.contains('open')) ok.focus();
      }, 50);
    });
  };

  function escapeHtml(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  // ---------------------------------------------------------------- Utilities

  Platform.formatTime = function (seconds) {
    seconds = Math.max(0, Math.floor(seconds));
    const h = Math.floor(seconds / 3600), m = Math.floor((seconds % 3600) / 60), s = seconds % 60;
    const mm = String(m).padStart(2, '0'), ss = String(s).padStart(2, '0');
    return h > 0 ? h + ':' + mm + ':' + ss : m + ':' + ss;
  };

  /**
   * Restzeit bis zu einer Frist in Worten – gleiches Format wie
   * format_remaining() in PHP: "4 Tagen 6 Std.", "5 Std. 12 Min.", "7 Min."
   */
  Platform.formatRemaining = function (seconds) {
    seconds = Math.max(0, Math.floor(seconds));
    const days = Math.floor(seconds / 86400);
    const hours = Math.floor((seconds % 86400) / 3600);
    const mins = Math.floor((seconds % 3600) / 60);

    if (days > 0) {
      let text = days === 1 ? '1 Tag' : days + ' Tagen';
      if (hours > 0) text += ' ' + hours + ' Std.';
      return text;
    }
    if (hours > 0) return hours + ' Std.' + (mins > 0 ? ' ' + mins + ' Min.' : '');
    if (mins > 0) return mins + ' Min.';
    return 'unter einer Minute';
  };

  Platform.escapeHtml = escapeHtml;

  /** Erfolgs-Symbol als SVG; nutzt das feste Symbol-Sprite der Seite. */
  function achievementIconHtml(name, size) {
    let key = typeof name === 'string' && /^[a-z0-9-]+$/.test(name) ? name : '';
    if (!key || !document.getElementById('ach-sym-' + key)) key = 'trophy';
    const px = Number(size) > 0 ? Math.round(Number(size)) : 18;
    return '<svg class="icon ach-symbol" width="' + px + '" height="' + px + '" viewBox="0 0 24 24"'
      + ' aria-hidden="true" focusable="false" data-ach-icon="' + key + '">'
      + '<use href="#ach-sym-' + key + '"></use></svg>';
  }
  Platform.achievementIconHtml = achievementIconHtml;

  /**
   * Mini-Vitrine als HTML: bis zu drei Erfolgs-Icons mit Hinweistext und
   * Link zum Profil. Erwartet die Daten aus der Server-API (mini_showcase).
   */
  function miniShowcaseHtml(user) {
    if (!user || !Array.isArray(user.mini_showcase)) return '';
    const items = user.mini_showcase.slice(0, 3).filter(function (it) {
      return it && typeof it.url === 'string' && it.url !== '';
    });
    if (!items.length) return '';
    return '<span class="mini-vitrine" data-mini-vitrine>' + items.map(function (it) {
      const icon = achievementIconHtml(it.icon, 14);
      const title = escapeHtml(it.title ? String(it.title) : 'Zum Profil');
      return '<a class="mini-vitrine-item" href="' + escapeHtml(String(it.url)) + '"'
        + ' title="' + title + '" aria-label="' + title + '">'
        + '<span class="mini-vitrine-icon" aria-hidden="true">' + icon + '</span></a>';
    }).join('') + '</span>';
  }
  Platform.miniShowcaseHtml = miniShowcaseHtml;

  /** CSS-Klasse des Nameneffekts aus der Server-API (nur Katalogwerte). */
  function nameEffectClass(user) {
    const cls = user && typeof user.name_effect === 'string' ? user.name_effect.trim() : '';
    return /^name-effect-[a-z0-9-]+$/.test(cls) ? cls : '';
  }

  /** Spielername mit ausgerüstetem Namenseffekt; der Rest bleibt beim Aufrufer. */
  function userNameHtml(user) {
    const raw = user && user.username != null && user.username !== '' ? String(user.username) : '?';
    const name = escapeHtml(raw);
    const cls = nameEffectClass(user);
    return cls ? '<span class="' + cls + '">' + name + '</span>' : name;
  }

  /** Titel-Chip neben einem Spielernamen; leer ohne Titel. */
  function titleChipHtml(user) {
    const title = user && typeof user.title === 'string' ? user.title.trim() : '';
    return title ? '<span class="user-title">' + escapeHtml(title) + '</span>' : '';
  }
  Platform.nameEffectClass = nameEffectClass;
  Platform.userNameHtml = userNameHtml;
  Platform.titleChipHtml = titleChipHtml;

  // ---------------------------------------------------------------- Navigation (mobil)

  /**
   * Callback erst ausführen, wenn das DOM steht. Wichtig, weil platform.js
   * bereits im <head> geladen wird – Elemente der Navbar existieren dort
   * noch nicht, und der Handler würde sonst NIE gebunden werden (Bug:
   * Hamburger-Menü reagiert im Hochformat nicht).
   */
  function onReady(fn) {
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', fn, { once: true });
    } else {
      fn();
    }
  }

  onReady(function () {
    const navToggle = document.querySelector('.nav-toggle');
    const navLinks = document.querySelector('.nav-links');
    if (!navToggle || !navLinks) return;

    function setNavOpen(open) {
      navLinks.classList.toggle('open', open);
      // Nach dem Scrollen soll das Menü beim nächsten Öffnen wieder oben starten.
      if (open) navLinks.scrollTop = 0;
      navToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
      navToggle.setAttribute('aria-label', open ? 'Menü schließen' : 'Menü öffnen');
    }

    // Beim Wechsel zurück auf Desktop darf kein ausgeblendetes, aber als
    // geöffnet markiertes Menü zurückbleiben.
    const navBreakpoint = window.matchMedia('(max-width: 1024px)');
    function syncNavBreakpoint() {
      if (!navBreakpoint.matches && navLinks.classList.contains('open')) setNavOpen(false);
    }
    window.addEventListener('resize', syncNavBreakpoint, { passive: true });

    navToggle.addEventListener('click', function (e) {
      e.stopPropagation();
      setNavOpen(!navLinks.classList.contains('open'));
    });
    // Klick auf einen Link schließt das Menü wieder
    navLinks.addEventListener('click', function (e) {
      if (e.target.tagName === 'A') setNavOpen(false);
    });
    // Klick außerhalb schließt das Menü
    document.addEventListener('click', function (e) {
      if (navLinks.classList.contains('open') && !navLinks.contains(e.target) && e.target !== navToggle) {
        setNavOpen(false);
      }
    });
    // Escape schließt das Menü und gibt den Fokus zurück. Tab bleibt im Menü.
    document.addEventListener('keydown', function (e) {
      if (!navLinks.classList.contains('open')) return;
      if (e.key === 'Escape') {
        setNavOpen(false);
        navToggle.focus();
        return;
      }
      if (e.key === 'Tab') {
        const focusables = [navToggle].concat(Array.from(navLinks.querySelectorAll('a, button, input, select, textarea, [tabindex]:not([tabindex="-1"])')))
          .filter(function (el) { return !el.disabled && el.offsetParent !== null; });
        if (!focusables.length) return;
        const first = focusables[0];
        const last = focusables[focusables.length - 1];
        if (e.shiftKey && document.activeElement === first) {
          e.preventDefault();
          last.focus();
        } else if (!e.shiftKey && document.activeElement === last) {
          e.preventDefault();
          first.focus();
        }
      }
    });
  });

  // ---------------------------------------------------------------- Konto-Menü
  // <details> funktioniert auch ohne JS; hier nur Außenklick/Escape/Linkwahl.
  onReady(function () {
    const menu = document.querySelector('.account-menu');
    if (!menu) return;
    function closeMenu(returnFocus) {
      if (!menu.open) return;
      menu.open = false;
      if (returnFocus) {
        const summary = menu.querySelector('summary');
        if (summary) summary.focus();
      }
    }
    document.addEventListener('click', function (e) {
      if (menu.open && !menu.contains(e.target)) closeMenu(false);
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && menu.open) closeMenu(true);
    });
    menu.addEventListener('click', function (e) {
      if (e.target.closest('a')) closeMenu(false);
    });
  });

  // ---------------------------------------------------------------- Benachrichtigungen (Einladungen & laufende Partien)

  /** Match-ID der gerade offenen 1v1-Seite (von versus.js gesetzt) – unterdrückt das Banner dort. */
  Platform.currentMatchId = null;

  const seenMatchBanners = new Set();

  function ensureMatchBanner() {
    let b = document.getElementById('platform-match-banner');
    if (!b) {
      b = document.createElement('div');
      b.id = 'platform-match-banner';
      b.className = 'match-banner';
      b.hidden = true;
      document.body.appendChild(b);
    }
    return b;
  }

  /** Badge + Partie-Banner aktualisieren. */
  Platform.refreshNotifications = async function () {
    if (Platform.isGuest || !document.body) return null;
    const res = await api('/invites.php?action=poll', null, 'GET');
    if (!res || !res.ok) return res;

    const link = document.getElementById('nav-invites');
    const badge = document.getElementById('nav-invite-badge');
    const n = (res.incoming_count || 0) | 0;
    const matches = res.active_matches || [];
    if (link && badge) {
      link.hidden = (n === 0 && matches.length === 0);
      badge.hidden = n === 0;
      badge.textContent = n > 9 ? '9+' : String(n);
    }

    // Banner für laufende Partien (jeweils einmal pro Seitenaufruf)
    matches.forEach(function (m) {
      if (seenMatchBanners.has(m.match_id)) return;
      if (String(Platform.currentMatchId) === String(m.match_id)) return;
      seenMatchBanners.add(m.match_id);
      const b = ensureMatchBanner();
      const opponent = m.opponent || {};
      const opponentName = opponent.username || m.opponent_name;
      const opponentDisplay = {
        username: opponentName,
        title: opponent.title || '',
        name_effect: opponent.name_effect || '',
      };
      b.innerHTML = '<span>Deine Partie gegen <b>' + userNameHtml(opponentDisplay) + '</b>'
        + titleChipHtml(opponentDisplay) + miniShowcaseHtml(opponent) + ' läuft!</span>' +
        '<a class="btn btn-primary btn-sm" href="' + encodeURI(m.url) + '">Zum Spiel</a>';
      b.hidden = false;
    });

    return res;
  };

  /** Polling starten (nur für eingeloggte Nutzer, alle 20 s). */
  Platform.startNotifications = function () {
    if (Platform._notifTimer || Platform.isGuest) return;
    const tick = function () { Platform.refreshNotifications().catch(function () {}); };
    const begin = function () {
      tick();
      Platform._notifTimer = setInterval(tick, 20000);
    };
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', begin, { once: true });
    } else {
      begin();
    }
  };

  Platform.startNotifications();

  // ---------------------------------------------------------------- Cookie-Hinweis

  /**
   * Notwendige Cookies (Session + optional Remember-Me) sind immer aktiv.
   * Die anonyme Nutzungsstatistik ist freiwillig und wird nur nach
   * ausdrücklicher Einwilligung erfasst – für Gäste gar nicht.
   */
  function cookieNoticeBase() {
    let base = '';
    if (Platform.apiBase) base = Platform.apiBase.replace(/\/api\/?$/, '');
    return base;
  }

  function cookieChoice() {
    try { return localStorage.getItem('nexus_cookie_notice_v2') || ''; } catch (e) { return ''; }
  }

  function setCookieChoice(value) {
    try { localStorage.setItem('nexus_cookie_notice_v2', value); } catch (e) { /* ignore */ }
  }

  function showCookieNotice() {
    const consentMeta = document.querySelector('meta[name="analytics-consent"]');
    if (consentMeta && consentMeta.content === '1') return; // bereits eingewilligt
    if (cookieChoice() !== '' || !document.body || document.getElementById('cookie-notice')) return;

    const base = cookieNoticeBase();
    const loggedIn = !Platform.isGuest;
    const bar = document.createElement('div');
    bar.id = 'cookie-notice';
    bar.setAttribute('role', 'dialog');
    bar.setAttribute('aria-label', 'Cookie- und Datenschutz-Hinweis');

    const text = document.createElement('span');
    text.className = 'cookie-notice-text';
    text.innerHTML =
      '<strong>Notwendig:</strong> Anmelde-Session und optional „Angemeldet bleiben“. ' +
      'Die <strong>anonyme Nutzungsstatistik</strong> (Seitenaufrufe, Gerät, Browser, Bildschirmgröße, ' +
      'grobe Region aus Zeitzone/Sprache – keine IP, keine Werbung, keine Drittanbieter) ist freiwillig. ' +
      'Mehr in der <a href="' + escapeHtml(base + '/datenschutz.php') + '">Datenschutzerklärung</a> und den ' +
      '<a href="' + escapeHtml(base + '/nutzungsbedingungen.php') + '">Nutzungsbedingungen</a>.';

    const actions = document.createElement('div');
    actions.className = 'cookie-notice-actions';

    const close = function (choice) {
      setCookieChoice(choice);
      bar.classList.remove('open');
      setTimeout(function () {
        bar.remove();
        // Erst nach dem Cookie-Hinweis zeigen, sonst überdeckt der Stapel
        // beider Balken auf schmalen Bildschirmen die Spielkarte.
        if (installRequested) {
          const kind = installRequested;
          installRequested = null;
          showInstallBanner(kind);
        }
      }, 250);
    };

    if (loggedIn) {
      const deny = document.createElement('button');
      deny.type = 'button';
      deny.className = 'btn btn-ghost btn-sm';
      deny.textContent = 'Nur notwendige';
      deny.addEventListener('click', function () { close('necessary'); });

      const allow = document.createElement('button');
      allow.type = 'button';
      allow.className = 'btn btn-primary btn-sm';
      allow.textContent = 'Statistik erlauben';
      allow.addEventListener('click', async function () {
        allow.disabled = true;
        allow.textContent = 'Speichere…';
        const res = await Platform.post('/analytics-consent.php', { consent: true });
        if (res.ok) {
          setCookieChoice('granted');
          bar.classList.remove('open');
          setTimeout(function () { location.reload(); }, 200);
        } else {
          allow.disabled = false;
          allow.textContent = 'Statistik erlauben';
          Platform.toast(res.error || 'Einwilligung konnte nicht gespeichert werden.', 'error');
        }
      });

      actions.appendChild(deny);
      actions.appendChild(allow);
    } else {
      const ok = document.createElement('button');
      ok.type = 'button';
      ok.className = 'btn btn-primary btn-sm';
      ok.textContent = 'Verstanden';
      ok.addEventListener('click', function () { close('necessary'); });
      actions.appendChild(ok);
    }

    bar.appendChild(text);
    bar.appendChild(actions);
    hideInstallBanner(); // niemals beide Balken gleichzeitig stapeln
    document.body.appendChild(bar);
    requestAnimationFrame(function () { bar.classList.add('open'); });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', showCookieNotice, { once: true });
  } else {
    showCookieNotice();
  }

  // ---------------------------------------------------------------- PWA: App-Installation

  const INSTALL_KEY = 'nexus_install_prompt';   // Zeitstempel der letzten Abweisung
  const INSTALL_RETRY_DAYS = 14;                // Nach Ablehnen frühestens so oft wieder fragen

  let deferredInstallEvent = null;
  let installRequested = null; // Anfrage wartet auf das Ende des Cookie-Hinweises

  function installBase() {
    let base = '';
    if (Platform.apiBase) base = Platform.apiBase.replace(/\/api\/?$/, '');
    return base;
  }

  function isStandalone() {
    return window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
  }

  /** 'ios' | 'android' (alle Chromium-Browser mit Install-Event) | null */
  function installKind() {
    if (deferredInstallEvent) return 'android';
    const ua = navigator.userAgent || '';
    const isIOS = /iphone|ipod/i.test(ua) || (/macintosh/i.test(ua) && navigator.maxTouchPoints > 1);
    if (isIOS) return 'ios';
    return null;
  }

  function installSnoozed() {
    let last = 0;
    try { last = parseInt(localStorage.getItem(INSTALL_KEY) || '0', 10) || 0; } catch (e) {}
    return (Date.now() - last) < INSTALL_RETRY_DAYS * 86400000;
  }

  window.addEventListener('beforeinstallprompt', function (e) {
    e.preventDefault();
    deferredInstallEvent = e;
    scheduleInstallBanner();
  });

  window.addEventListener('appinstalled', function () {
    hideInstallBanner();
    try { localStorage.setItem(INSTALL_KEY, String(Date.now())); } catch (e) {}
    Platform.toast('NEXUS Arcade wurde installiert!', 'success');
  });

  function hideInstallBanner() {
    const el = document.getElementById('install-banner');
    if (el) el.remove();
  }

  const SHARE_ICON =
    '<svg class="install-inline-icon" viewBox="0 0 24 24" width="17" height="17" fill="currentColor" aria-hidden="true">' +
    '<path d="M12 1.8l4.4 4.4h-2.8v7.4h-3.2V6.2H7.6L12 1.8z"/>' +
    '<path d="M6.2 8.6H3.4v13.6h17.2V8.6h-2.8v2.2h.6v9.2H5.6v-9.2h.6V8.6z"/></svg>';

  /**
   * Install-Hinweis zeigen.
   * kind='android': eigener Button → beforeinstallprompt.prompt()
   * kind='ios'    : Anleitung (Teilen → "Zum Home-Bildschirm"), da Safari
   *                 kein beforeinstallprompt unterstützt.
   */
  function showInstallBanner(kind) {
    if (!document.body || isStandalone() || document.getElementById('install-banner')) return;
    // Cookie-Hinweis hat Vorrang (wird nach dem Schließen erneut angefordert).
    if (document.getElementById('cookie-notice')) {
      installRequested = kind;
      return;
    }

    const bar = document.createElement('div');
    bar.id = 'install-banner';
    bar.setAttribute('role', 'dialog');
    bar.setAttribute('aria-label', 'App installieren');
    const icon = document.createElement('img');
    icon.className = 'install-icon';
    icon.src = installBase() + '/assets/img/icon-192.png';
    icon.alt = '';
    bar.appendChild(icon);

    const copy = document.createElement('div');
    copy.className = 'install-copy';
    if (kind === 'ios') {
      copy.innerHTML =
        '<b>Zum Home-Bildschirm hinzufügen</b>' +
        '<span>In Safari ' + SHARE_ICON + ' <b>Teilen</b> tippen und dann <b>„Zum Home-Bildschirm“</b> wählen.</span>';
    } else {
      copy.innerHTML =
        '<b>NEXUS Arcade als App installieren</b>' +
        '<span>Voller Bildschirm, Icon auf dem Startbildschirm – wie eine echte App.</span>';
    }
    bar.appendChild(copy);

    if (kind === 'android') {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'btn btn-primary btn-sm';
      btn.textContent = 'Installieren';
      btn.addEventListener('click', async function () {
        if (!deferredInstallEvent) return;
        deferredInstallEvent.prompt();
        try {
          const choice = await deferredInstallEvent.userChoice;
          if (choice && choice.outcome === 'accepted') {
            hideInstallBanner();
            return; // appinstalled-Event erledigt den Rest
          }
        } catch (e) { /* Nutzer abgebrochen */ }
        dismissInstall();
      });
      bar.appendChild(btn);
      bar.classList.add('has-action'); // kompakte Darstellung ohne Beschreibung
    }

    const close = document.createElement('button');
    close.type = 'button';
    close.className = 'install-close';
    close.setAttribute('aria-label', 'Schließen');
    close.textContent = '✕';
    close.addEventListener('click', dismissInstall);
    bar.appendChild(close);

    document.body.appendChild(bar);
    requestAnimationFrame(function () { bar.classList.add('open'); });
  }

  function dismissInstall() {
    try { localStorage.setItem(INSTALL_KEY, String(Date.now())); } catch (e) {}
    const el = document.getElementById('install-banner');
    if (el) {
      el.classList.remove('open');
      setTimeout(function () { el.remove(); }, 250);
    }
  }

  /** Automatisch zeigen (leicht verzögert, damit die Seite zuerst lädt). */
  function scheduleInstallBanner() {
    const kind = installKind();
    if (!kind || isStandalone() || installSnoozed()) return;
    setTimeout(function () { showInstallBanner(kind); }, 2200);
  }

  /** Test-/Debug-Hook (auch nützlich für Support). */
  Platform.showInstallBanner = function (kind) { showInstallBanner(kind === 'ios' ? 'ios' : 'android'); };

  // Service Worker registrieren (localhost & HTTPS; still scheitern erlaubt)
  if ('serviceWorker' in navigator) {
    onReady(function () {
      const host = location.hostname;
      if (location.protocol !== 'https:' && host !== 'localhost' && host !== '127.0.0.1') return;
      // Version aus dem <meta>-Tag: ändert sich ein Asset, bekommt der Service
      // Worker eine neue URL und damit einen neuen Cache-Namen.
      var meta = document.querySelector('meta[name="asset-version"]');
      var ver = meta && meta.content ? '?v=' + encodeURIComponent(meta.content) : '';
      navigator.serviceWorker.register(installBase() + '/sw.js' + ver).catch(function () {});
    });
  }

  window.Platform = Platform;
})();
