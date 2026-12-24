/**
 * NEXUS Arcade – gemeinsame 1v1-Spielwahl
 * ============================================================================
 * Ein Dialog für Profil und Freundesliste. Der auslösende Button trägt
 * data-versus-pick="<user-id>" und data-versus-name="<username>"; die Spiele
 * (inklusive Freischaltung beider Spieler) kommen von
 * api/invites.php?action=pick.
 *
 * Der Gegnername zeigt die Mini-Vitrine aus api/invites.php?action=pick
 * (Icons mit Hinweistext und Profil-Link). Nach dem Senden meldet das Skript
 * das Event versus:challenge-sent, damit Seiten ihre Einladungsliste
 * auffrischen können.
 */
(function () {
  'use strict';

  const P = window.Platform;
  const overlay = document.getElementById('vs-picker');
  if (!P || !overlay) return;

  const grid = document.getElementById('vs-picker-grid');
  const opponentWrap = overlay.querySelector('[data-vs-picker-opponent]');
  const titleLabel = overlay.querySelector('#vs-picker-label');
  if (!opponentWrap) return;

  const ICON_ARROW = '<svg class="icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M4.5 12h15M13 5.5l6.5 6.5-6.5 6.5"/></svg>';
  const ICON_LOCK = '<svg class="icon" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><rect x="5" y="10" width="14" height="10" rx="2"/><path d="M8 10V7.5a4 4 0 0 1 8 0V10"/></svg>';

  let target = null;
  let trigger = null;
  let games = [];
  let busy = false;
  let requestSeq = 0;

  function esc(value) {
    return P.escapeHtml(String(value == null ? '' : value));
  }

  /** Gegnername samt Titel, Namenseffekt und Mini-Vitrine (Icons mit Hinweistext und Profil-Link). */
  function renderTarget(user) {
    const name = user && user.username ? String(user.username) : 'diesen Spieler';
    const mini = user && typeof P.miniShowcaseHtml === 'function' ? P.miniShowcaseHtml(user) : '';
    const effect = user && typeof P.nameEffectClass === 'function' ? P.nameEffectClass(user) : '';
    const title = user && typeof P.titleChipHtml === 'function' ? P.titleChipHtml(user) : '';
    opponentWrap.innerHTML = '<span data-vs-picker-name' + (effect ? ' class="' + esc(effect) + '"' : '') + '>'
      + esc(name) + '</span>' + title + mini;
    // Der zugängliche Dialogname bleibt reiner Text ohne die Icon-Links.
    if (titleLabel) titleLabel.textContent = '1v1 gegen ' + name;
  }

  function setOpen(open) {
    overlay.classList.toggle('open', open);
    overlay.inert = !open;
    if (open) overlay.removeAttribute('aria-hidden');
    else overlay.setAttribute('aria-hidden', 'true');
    document.body.style.overflow = open ? 'hidden' : '';
    if (!open && trigger && typeof trigger.focus === 'function') trigger.focus();
  }

  function tileHtml(game) {
    const art = '<span class="vs-pick-art" aria-hidden="true">' + game.art + '</span>';
    const body = '<span class="vs-pick-body">'
      + '<span class="vs-pick-name">' + esc(game.name) + '</span>'
      + '<span class="vs-pick-meta">' + esc(game.available ? game.meta : game.reason) + '</span>'
      + '</span>';
    if (!game.available) {
      return '<div class="vs-pick is-locked">' + art + body
        + '<span class="vs-pick-lock" aria-hidden="true">' + ICON_LOCK + '</span></div>';
    }
    return '<button type="button" class="vs-pick" data-pick-game="' + esc(game.key) + '">'
      + art + body
      + '<span class="vs-pick-go" aria-hidden="true">' + ICON_ARROW + '</span>'
      + '</button>';
  }

  function renderGames() {
    grid.innerHTML = games.length
      ? games.map(tileHtml).join('')
      : '<p class="text-muted mb-0">Keine 1v1-Spiele verfügbar.</p>';
    const first = grid.querySelector('button[data-pick-game]');
    if (first) first.focus();
  }

  async function open(btn) {
    const uid = Number(btn.dataset.versusPick);
    if (!uid) return;
    trigger = btn;
    target = { id: uid, username: btn.dataset.versusName || '', title: '', name_effect: '', mini_showcase: [] };
    busy = false;
    games = [];
    renderTarget(target);
    grid.innerHTML = '<p class="text-muted mb-0">Wird geladen…</p>';
    setOpen(true);

    const seq = ++requestSeq;
    const res = await P.get('/invites.php?action=pick&user_id=' + encodeURIComponent(uid));
    if (seq !== requestSeq) return; // inzwischen wurde ein anderes Ziel geöffnet
    if (!res || !res.ok) {
      grid.innerHTML = '<p class="text-muted mb-0">'
        + esc((res && res.error) || 'Spiele konnten nicht geladen werden.') + '</p>';
      return;
    }
    target.username = res.username || target.username;
    target.title = typeof res.title === 'string' ? res.title : '';
    target.name_effect = typeof res.name_effect === 'string' ? res.name_effect : '';
    target.mini_showcase = Array.isArray(res.mini_showcase) ? res.mini_showcase : [];
    renderTarget(target);
    games = res.games || [];
    renderGames();
  }

  async function send(gameKey) {
    if (busy || !target) return;
    const game = games.find(function (g) { return g.key === gameKey; });
    if (!game || !game.available) return;

    busy = true;
    Array.prototype.forEach.call(grid.querySelectorAll('button[data-pick-game]'), function (b) {
      b.disabled = true;
    });

    const payload = { action: 'send', user_id: target.id, game_key: gameKey };
    // Schach braucht eine Zeitkontrolle; gewertet nur bei beidseitiger Elo-Schätzung.
    if (gameKey === 'chess') {
      payload.rated = !!game.rated;
      payload.time_control = { base_seconds: 300, increment_seconds: 3 };
    }

    const res = await P.post('/invites.php', payload);
    busy = false;
    if (res && res.ok) {
      P.toast(res.message || 'Herausforderung gesendet!', 'success');
      setOpen(false);
      document.dispatchEvent(new CustomEvent('versus:challenge-sent', {
        detail: { userId: target.id, gameKey: gameKey },
      }));
      return;
    }
    P.toast((res && res.error) || 'Fehler beim Senden.', 'error');
    Array.prototype.forEach.call(grid.querySelectorAll('button[data-pick-game]'), function (b) {
      b.disabled = false;
    });
  }

  // Auslöser (Profil-Button, Freundesliste) – delegiert, damit auch später
  // gerenderte Freundeszeilen funktionieren.
  document.addEventListener('click', function (event) {
    const btn = event.target.closest('[data-versus-pick]');
    if (!btn) return;
    event.preventDefault();
    open(btn);
  });

  overlay.querySelectorAll('[data-vs-picker-close]').forEach(function (btn) {
    btn.addEventListener('click', function () { setOpen(false); });
  });

  overlay.addEventListener('click', function (event) {
    if (event.target === overlay) {
      setOpen(false);
      return;
    }
    const tile = event.target.closest('[data-pick-game]');
    if (tile) send(tile.dataset.pickGame);
  });

  document.addEventListener('keydown', function (event) {
    if (!overlay.classList.contains('open')) return;
    if (event.key === 'Escape') { setOpen(false); return; }
    if (event.key !== 'Tab') return;
    // Fokus im Dialog halten (aria-modal).
    const list = Array.from(overlay.querySelectorAll('button:not([disabled]), a[href]'));
    if (!list.length) return;
    const first = list[0];
    const last = list[list.length - 1];
    if (!overlay.contains(document.activeElement)) {
      event.preventDefault();
      first.focus();
      return;
    }
    if (event.shiftKey && document.activeElement === first) {
      event.preventDefault();
      last.focus();
    } else if (!event.shiftKey && document.activeElement === last) {
      event.preventDefault();
      first.focus();
    }
  });
})();
