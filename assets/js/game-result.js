/**
 * NEXUS Arcade – gemeinsamer Rundenabschluss
 * ==========================================
 * Ein Result-Hub für alle Spiele:
 *  - einheitliche Darstellung von Ergebnis, Statistiken, Belohnung und Aktionen
 *  - Fokus wandert in den Dialog, bleibt dort und kehrt danach zurück
 *  - Hintergrund wird inert; die Seite scrollt nicht weiter
 *  - × oben rechts schließt den Hub
 *  - Enter löst die Hauptaktion der Runde aus (z. B. „Neue Runde“)
 *  - Rangliste, Tagesrangliste, 7-Tage-Rangliste und Gast-Hinweis kommen aus
 *    einer Quelle
 *
 * Verwendung:
 *   GameResult.show({
 *     gameKey: 'g2048',
 *     difficulty: 'easy',        // optional, für die Ranglisten-URL
 *     daily: false,               // Tages-Challenge?
 *     dailyRank: true,            // Tagesrangliste auch bei normalen Runden
 *     kicker: 'Hinweis',          // statt „Runde abgeschlossen“
 *     tone: 'win' | 'loss' | 'draw' | 'neutral',
 *     title: 'Runde beendet',
 *     subtitle: '…',
 *     subtitleHtml: '…',          // optional: sicheres HTML für den Untertitel
 *     stats: [{ label: 'Score', value: '1.234' }],
 *     // valueHtml: optionales sicheres HTML je Kennzahl (Eingaben vorher escapen)
 *     rewardHtml: '<strong>+80 Punkte</strong> · +12 XP',
 *     note: 'Gastmodus – Ergebnisse werden nicht gespeichert.',
 *     actions: [{ label: 'Neues Spiel', variant: 'primary', onClick: … }],
 *     autoActions: true,          // Rangliste/Daily/Gast/Übersicht anhängen
 *     mount: element,             // z. B. Fullscreen-Bühne; Standard body
 *     dismissible: false,         // Escape und X bleiben gesperrt (z. B. Extra-Chance)
 *     enterAction: true,          // Enter löst die Hauptaktion auch dann aus
 *     quickStart: true,           // kurzer Hinweis statt Hub, Hauptaktion startet automatisch
 *     flashTitle: '…'             // Text des kurzen Hinweises (z. B. Lösung beim Verlust)
 *   });
 *
 *   Elemente mit data-result-keep-active (z. B. „Vollbild beenden“) bleiben
 *   neben dem Dialog bedienbar und gehören zum Fokusring.
 *
 *   GameResult.hide();
 *   GameResult.isOpen();
 *   GameResult.guestNote({ localBest: true, localSave: true });
 */
(function () {
  'use strict';

  const P = window.Platform;
  if (!P) return;

  const TROPHY =
    '<svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="currentColor" ' +
    'stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
    '<path d="M8 4h8v5a4 4 0 0 1-8 0z"/>' +
    '<path d="M8 5H4.5v2.5A3.5 3.5 0 0 0 8 11M16 5h3.5v2.5A3.5 3.5 0 0 1 16 11"/>' +
    '<path d="M12 13v3M9 20h6M10 20v-2h4v2"/></svg>';
  const CROSS =
    '<svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="currentColor" ' +
    'stroke-width="1.8" stroke-linecap="round" aria-hidden="true">' +
    '<path d="M6 6l12 12M18 6 6 18"/></svg>';
  const DASH =
    '<svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="currentColor" ' +
    'stroke-width="1.8" stroke-linecap="round" aria-hidden="true">' +
    '<path d="M5 12h14"/></svg>';
  const FLAG =
    '<svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="currentColor" ' +
    'stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
    '<path d="M5 21V4M5 4h11l-2 4 2 4H5"/></svg>';

  let active = null;
  let liveRegion = null;
  let pendingQuick = null;
  let flashEl = null;
  let flashTimer = null;

  function iconFor(tone) {
    if (tone === 'loss') return CROSS;
    if (tone === 'draw') return DASH;
    if (tone === 'neutral') return FLAG;
    return TROPHY;
  }

  function escapeHtml(value) {
    return String(value).replace(/[&<>"]/g, function (ch) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[ch];
    });
  }

  /** Einheitlicher Belohnungstext aus der submit-score-Antwort. */
  function rewardHtml(awarded) {
    if (!awarded) return '';
    // Saison-Looks erscheinen auch dann, wenn die Runde 0 Restpunkte bringt
    // (z. B. Kronendoku oder Gleiswerk nach Sofortgutschrift).
    const seasonUnlocks = awarded.season_unlocks || [];
    const seasonHtml = seasonUnlocks.length
      ? '<div class="result-hub-achievements result-hub-seasons">' + seasonUnlocks.map(function (unlock) {
        const items = Array.isArray(unlock.items) ? unlock.items : [];
        return '<span class="result-hub-achievement">'
          + (unlock.icon ? '<span aria-hidden="true">' + escapeHtml(unlock.icon) + '</span> ' : '')
          + 'Saison-Look: <strong>' + escapeHtml(unlock.name || '') + '</strong>'
          + (items.length ? ' – ' + escapeHtml(items.join(', ')) : '') + '</span>';
      }).join('') + '</div>'
      : '';
    if (!(awarded.points > 0)) return seasonHtml;
    let html = '<strong>+' + Number(awarded.points) + ' Punkte</strong> · +' + Number(awarded.xp || 0) + ' XP';
    const record = awarded.record && typeof awarded.record === 'object' ? awarded.record : null;
    const structuredPersonal = !!record && Number(record.personal_bonus) > 0;
    const difficulty = record && record.difficulty_label
      ? ' (' + escapeHtml(record.difficulty_label) + ')'
      : '';
    const unit = function (value) {
      return escapeHtml(Number(value) === 1 ? record.unit_one : record.unit_many);
    };
    const number = function (value) {
      return Number(value || 0).toLocaleString('de-DE');
    };
    const multiplier = function (value) {
      return Number(value || 1).toLocaleString('de-DE', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
      });
    };
    if (structuredPersonal) {
      html += '<br>Rekord' + difficulty + ': ' + number(record.score) + ' ' + unit(record.score)
        + ' statt ' + number(record.previous_best)
        + ' · ×' + multiplier(record.multiplier)
        + ' (' + number(record.record_points) + ' statt ' + number(record.base_points) + ' Punkte)';
    } else if (awarded.personal_best) {
      html += '<br>Neuer persönlicher Rekord!';
    }
    if (record && record.world) {
      html += '<br>Allzeit-Rekord' + difficulty + ': +' + number(record.world_bonus)
        + ' Punkte (bisher ' + number(record.world_previous_best) + ' '
        + unit(record.world_previous_best) + ')';
    }
    const cap = awarded.daily_cap;
    if (cap && cap.free_pass) {
      html += '<br>Freipass aktiv – die volle Belohnung zählt heute.';
    } else if (cap && (cap.capped || cap.reached)) {
      // Volle und gekürzte Belohnung nebeneinander zeigen. Der Mindestpunkt
      // ist kein Fehler, sondern die Folge des Tageslimits.
      const limit = Number(cap.limit || 0);
      const full = Number(cap.full_points || 0);
      const credited = Number(cap.credited_points != null ? cap.credited_points : awarded.points);
      html += '<br>Tageslimit' + (limit > 0 ? ' ' + limit.toLocaleString('de-DE') : '') + ': '
        + full.toLocaleString('de-DE') + ' → ' + credited.toLocaleString('de-DE')
        + (credited === 1 ? ' Punkt.' : ' Punkte.');
      html += cap.reached
        ? ' Limit erreicht – ab morgen gibt es wieder volle Punkte.'
        : ' Die Runde wurde auf den freien Rest gekürzt.';
    }
    if (awarded.level_up) html += '<br>Level-Up! Du bist jetzt Level ' + Number(awarded.level || 0) + '!';
    const achievements = awarded.achievements || [];
    if (achievements.length) {
      html += '<div class="result-hub-achievements">';
      achievements.forEach(function (achievement) {
        html += '<span class="result-hub-achievement">Erfolg: <strong>'
          + escapeHtml(achievement.name || '') + '</strong></span>';
      });
      html += '</div>';
    }
    html += seasonHtml;
    return html;
  }

  /** Einheitliche, ehrliche Gast-Meldung für Spiele mit lokalem Bestwert. */
  function guestNote(options) {
    if (options && options.localBest) {
      return options.localSave
        ? 'Gastmodus – Wertung und Rangliste werden nicht gespeichert. Bestwert und Spielstand bleiben nur auf diesem Gerät.'
        : 'Gastmodus – Wertung und Rangliste werden nicht gespeichert. Dein Bestwert bleibt nur auf diesem Gerät.';
    }
    if (options && options.localSave) {
      return 'Gastmodus – Wertung und Rangliste werden nicht gespeichert. Dein Spielstand bleibt nur auf diesem Gerät.';
    }
    return 'Gastmodus – Ergebnisse und Bestwerte werden nicht gespeichert.';
  }

  function ensureLiveRegion() {
    if (liveRegion && document.contains(liveRegion)) return liveRegion;
    liveRegion = document.createElement('p');
    liveRegion.className = 'sr-only';
    liveRegion.setAttribute('role', 'status');
    liveRegion.setAttribute('aria-live', 'polite');
    liveRegion.id = 'result-hub-live';
    document.body.appendChild(liveRegion);
    return liveRegion;
  }

  /** Alle Geschwister auf dem Pfad zum Overlay inert machen – nicht das Overlay selbst. */
  function setBackgroundInert(node, on, store) {
    if (!on) {
      store.forEach(function (entry) { entry.el.inert = entry.was; });
      store.length = 0;
      return;
    }
    let current = node;
    while (current && current.parentElement) {
      const parent = current.parentElement;
      Array.prototype.forEach.call(parent.children, function (child) {
        if (child === current || child === liveRegion) return;
        // Ein Notausstieg (z. B. „Vollbild beenden“) bleibt über dem Dialog bedienbar.
        if (child.hasAttribute('data-result-keep-active')) return;
        store.push({ el: child, was: !!child.inert });
        child.inert = true;
      });
      current = parent;
    }
  }

  function removeFlash() {
    if (flashTimer) { clearTimeout(flashTimer); flashTimer = null; }
    if (flashEl) { flashEl.remove(); flashEl = null; }
  }

  /**
   * Kurzer, nicht blockierender Ergebnis-Hinweis beim Schnellstart.
   * flashTitle ersetzt den Text, wenn der Hinweis mehr als den Titel zeigen
   * muss (z. B. das Lösungswort einer verlorenen Wörtle-Runde).
   */
  function showFlash(opts) {
    removeFlash();
    if (!document.body) return;
    const el = document.createElement('div');
    el.className = 'result-flash' + (opts.flashTitle ? ' has-detail' : '');
    el.dataset.tone = opts.tone || 'neutral';
    el.setAttribute('role', 'status');
    el.setAttribute('aria-live', 'polite');
    el.innerHTML = '<span class="result-flash-icon" aria-hidden="true">' + iconFor(opts.tone) + '</span>'
      + '<span class="result-flash-text"></span>';
    el.querySelector('.result-flash-text').textContent = opts.flashTitle || opts.title || 'Runde beendet';
    document.body.appendChild(el);
    flashEl = el;
    const key = opts.gameKey || P.gameKey;
    const reduced = key && typeof P.reduceMotion === 'function' && P.reduceMotion(key);
    flashTimer = setTimeout(function () {
      if (flashEl === el) removeFlash();
    }, reduced ? 1500 : 2600);
  }

  function quickPrimary(opts) {
    const actions = opts.actions || [];
    return actions.find(function (action) {
      return action.variant === 'primary' && !action.href && typeof action.onClick === 'function';
    }) || null;
  }

  function quickStartAllowed(opts) {
    if (!opts.quickStart || opts.daily || opts.dismissible === false) return false;
    const key = opts.gameKey || P.gameKey;
    if (!key || typeof P.quickStart !== 'function' || !P.quickStart(key)) return false;
    return !!quickPrimary(opts);
  }

  function cancelQuickStart() {
    if (pendingQuick) {
      clearTimeout(pendingQuick.timer);
      pendingQuick = null;
    }
  }

  /**
   * Hauptaktion nach kurzer Pause ausführen, ohne den Result-Hub zu öffnen.
   * Wird auch von Servern mit Mindest-Rundenzeit genutzt (quickNext).
   */
  function scheduleQuickAction(opts, action) {
    cancelQuickStart();
    showFlash(opts);
    const key = opts.gameKey || P.gameKey;
    let delay = Math.max(0, Number(opts.quickStartDelay || opts.delay) || 0);
    if (key && typeof P.reduceMotion === 'function' && P.reduceMotion(key)) {
      const reduced = opts.quickStartReducedDelay !== undefined
        ? opts.quickStartReducedDelay : opts.reducedDelay;
      delay = reduced === undefined || reduced === null
        ? Math.min(delay, 120)
        : Math.max(0, Number(reduced) || 0);
    }
    const timer = setTimeout(function () {
      if (!pendingQuick || pendingQuick.timer !== timer) return;
      const currentKey = pendingQuick.gameKey;
      pendingQuick = null;
      // Wurde die Einstellung während der kurzen Pause ausgeschaltet, wird die
      // nächste Runde nicht automatisch gestartet.
      if (currentKey && typeof P.quickStart === 'function' && !P.quickStart(currentKey)) return;
      try { action(); } catch (e) { /* Spielaktion darf die Seite nicht blockieren */ }
    }, delay);
    pendingQuick = { timer: timer, gameKey: key };
  }

  /** Für Spiele mit Server-Wartezeit: nächste Runde sofort vormerken. */
  function quickNext(opts) {
    opts = opts || {};
    const key = opts.gameKey || P.gameKey;
    if (!key || opts.daily || typeof opts.action !== 'function') return false;
    if (typeof P.quickStart !== 'function' || !P.quickStart(key)) return false;
    if (active) active.close(false);
    scheduleQuickAction(opts, opts.action);
    return true;
  }

  function rankUrl(opts) {
    if (!opts.gameKey) return '';
    let url = P.url('leaderboard.php?board=game&game=' + encodeURIComponent(opts.gameKey));
    if (opts.difficulty) url += '&difficulty=' + encodeURIComponent(opts.difficulty);
    return url;
  }

  function dailyUrl(opts) {
    if (!opts.gameKey) return P.url('daily.php');
    return P.url('daily.php?game=' + encodeURIComponent(opts.gameKey));
  }

  function weekUrl() {
    return P.url('leaderboard.php?board=week');
  }

  function addAutoActions(list, opts, hasPrimary) {
    if (opts.autoActions === false) return list;
    let nextPrimary = hasPrimary;

    if (opts.daily || opts.dailyRank) {
      list.push({
        label: 'Tagesrangliste',
        href: dailyUrl(opts),
        variant: nextPrimary ? 'ghost' : 'primary',
      });
      nextPrimary = true;
    }

    if (opts.gameKey) {
      list.push({
        label: 'Rangliste',
        href: rankUrl(opts),
        variant: nextPrimary ? 'ghost' : 'primary',
      });
      nextPrimary = true;
    }

    list.push({
      label: '7-Tage-Rangliste',
      href: weekUrl(),
      variant: nextPrimary ? 'ghost' : 'primary',
    });
    nextPrimary = true;

    if (P.isGuest) {
      list.push({ label: 'Konto erstellen', href: P.url('register.php'), variant: 'ghost' });
    }

    list.push({ label: 'Spieleübersicht', href: P.url('games.php'), variant: 'ghost' });
    return list;
  }

  function createAction(action, close) {
    const tag = action.href ? 'a' : 'button';
    const el = document.createElement(tag);
    el.className = 'btn ' + (action.variant === 'primary' ? 'btn-primary' : 'btn-ghost');
    el.textContent = action.label;
    if (action.href) {
      el.href = action.href;
      if (action.target) el.target = action.target;
      if (action.target === '_blank') el.rel = 'noopener';
      return el;
    }
    el.type = 'button';
    el.addEventListener('click', function () {
      const fn = action.onClick;
      close(true);
      if (typeof fn === 'function') fn();
    });
    return el;
  }

  function show(opts) {
    opts = opts || {};
    // Ein neuer Ergebnis-Hub ersetzt jeden noch vorgemerkten Schnellstart.
    cancelQuickStart();
    if (quickStartAllowed(opts)) {
      if (active) active.close(false);
      scheduleQuickAction(opts, quickPrimary(opts).onClick);
      return { close: function () {}, quickStarted: true };
    }
    if (active) active.close(false);
    removeFlash();
    const closable = opts.dismissible !== false;

    const mount = opts.mount && document.contains(opts.mount) ? opts.mount : document.body;
    const previousFocus = document.activeElement;
    const inerted = [];
    const previousOverflow = document.body.style.overflow;

    const backdrop = document.createElement('div');
    backdrop.className = 'result-hub-backdrop';
    backdrop.innerHTML =
      '<section class="result-hub" role="dialog" aria-modal="true" ' +
      'aria-labelledby="result-hub-title" aria-describedby="result-hub-desc" tabindex="-1" ' +
      'data-tone="' + (opts.tone || 'neutral') + '">' +
      (closable ? '  <button type="button" class="result-hub-close" aria-label="Ergebnis schließen">✕</button>' : '') +
      '  <div class="result-hub-icon" aria-hidden="true">' + iconFor(opts.tone) + '</div>' +
      '  <p class="result-hub-kicker"></p>' +
      '  <h2 id="result-hub-title"></h2>' +
      '  <p class="result-hub-sub" id="result-hub-sub"></p>' +
      '  <span class="sr-only" id="result-hub-desc"></span>' +
      '  <div class="result-hub-stats"></div>' +
      '  <div class="result-hub-reward alert alert-success" hidden></div>' +
      '  <p class="result-hub-note" hidden></p>' +
      '  <div class="result-hub-actions"></div>' +
      '</section>';
    mount.appendChild(backdrop);

    const dialog = backdrop.querySelector('.result-hub');
    // Notausstiege (z. B. „Vollbild beenden“) bleiben aktiv und im Fokusring.
    const keepActive = Array.prototype.slice.call(
      mount.querySelectorAll('[data-result-keep-active]')
    );
    if (keepActive.some(function (el) { return el.offsetParent !== null; })) {
      // Der Dialog ist dann nicht vollständig modal; Screenreader müssen den
      // Ausstieg erreichen können.
      dialog.removeAttribute('aria-modal');
    }
    const kickerEl = backdrop.querySelector('.result-hub-kicker');
    const titleEl = backdrop.querySelector('#result-hub-title');
    const subEl = backdrop.querySelector('#result-hub-sub');
    const subDescEl = backdrop.querySelector('#result-hub-desc');
    const statsEl = backdrop.querySelector('.result-hub-stats');
    const rewardEl = backdrop.querySelector('.result-hub-reward');
    const noteEl = backdrop.querySelector('.result-hub-note');
    const actionsEl = backdrop.querySelector('.result-hub-actions');

    titleEl.textContent = opts.title || 'Runde beendet';
    kickerEl.textContent = opts.kicker || (opts.daily ? 'Tages-Challenge' : 'Runde abgeschlossen');
    const hasSubtitle = !!(opts.subtitle || opts.subtitleHtml);
    if (opts.subtitleHtml) subEl.innerHTML = String(opts.subtitleHtml);
    else subEl.textContent = opts.subtitle || '';
    subEl.hidden = !hasSubtitle;
    // Die Dialogbeschreibung bleibt reiner Text: Die Icon-Links im sichtbaren
    // Untertitel sollen nicht Teil der aria-describedby-Ansage sein.
    subDescEl.textContent = opts.subtitle || '';
    if (!hasSubtitle) dialog.removeAttribute('aria-describedby');

    (opts.stats || []).forEach(function (stat) {
      const box = document.createElement('div');
      box.className = 'result-hub-stat' + (stat.valueHtml ? ' has-rich-value' : '');
      const value = document.createElement('strong');
      if (stat.valueHtml) value.innerHTML = String(stat.valueHtml);
      else value.textContent = String(stat.value);
      const label = document.createElement('span');
      label.textContent = stat.label;
      box.appendChild(value);
      box.appendChild(label);
      statsEl.appendChild(box);
    });
    statsEl.hidden = !(opts.stats && opts.stats.length);

    if (opts.rewardHtml) {
      rewardEl.innerHTML = opts.rewardHtml;
      rewardEl.hidden = false;
    }
    if (opts.note) {
      noteEl.textContent = opts.note;
      noteEl.hidden = false;
    }

    const actions = (opts.actions || []).slice();
    // Enter soll die Runde fortsetzen – also die eigene Hauptaktion des Spiels,
    // nie eine automatisch angehängte (Rangliste, Übersicht, Konto).
    const enterAction = actions.find(function (a) {
      return a.variant === 'primary' && !a.href && typeof a.onClick === 'function';
    });
    const hasPrimary = actions.some(function (a) { return a.variant === 'primary'; });
    addAutoActions(actions, opts, hasPrimary);
    let primaryEl = null;
    actions.forEach(function (action) {
      const el = createAction(action, close);
      if (action === enterAction) primaryEl = el;
      actionsEl.appendChild(el);
    });
    // Ein nicht schließbarer Dialog (Extra-Chance) behält Enter nur, wenn das
    // Spiel es ausdrücklich erlaubt – Escape und X bleiben trotzdem gesperrt.
    const enterToRestart = !!primaryEl && (opts.dismissible !== false || opts.enterAction === true);

    function close(restoreFocus) {
      if (!active || active.backdrop !== backdrop) return;
      active = null;
      document.removeEventListener('keydown', onKey, true);
      setBackgroundInert(backdrop, false, inerted);
      document.body.style.overflow = previousOverflow;
      backdrop.remove();
      if (restoreFocus) {
        let target = opts.returnFocus && document.contains(opts.returnFocus)
          ? opts.returnFocus
          : previousFocus;
        if (!target || !document.contains(target) || target.disabled || target.offsetParent === null) {
          target = document.querySelector('main') || document.querySelector('.game-shell');
          if (target && !target.hasAttribute('tabindex')) {
            target.setAttribute('tabindex', '-1');
            target.addEventListener('blur', function () {
              target.removeAttribute('tabindex');
            }, { once: true });
          }
        }
        if (target && document.contains(target)) target.focus({ preventScroll: true });
      }
      if (typeof opts.onClose === 'function') opts.onClose();
    }

    const closeButton = backdrop.querySelector('.result-hub-close');
    if (closeButton) {
      closeButton.addEventListener('click', function () { close(true); });
    }

    function focusables() {
      // Notausstieg zuerst: So schließt Tab vom letzten Dialog-Knopf wieder
      // zum Ausstieg und Shift+Tab vom Ausstieg zurück in den Dialog.
      const items = keepActive.slice();
      Array.prototype.push.apply(
        items,
        dialog.querySelectorAll('button, a[href], [tabindex]:not([tabindex="-1"])')
      );
      return items.filter(function (el) {
        return !el.disabled && !el.inert && el.offsetParent !== null;
      });
    }

    function onKey(e) {
      if (e.key === 'Escape' && opts.dismissible) {
        e.preventDefault();
        close(true);
        return;
      }
      // Enter startet die nächste Runde. Ein bereits fokussierter Knopf oder
      // Link behält sein normales Verhalten, damit Tab+Enter gezielt wirkt.
      if (e.key === 'Enter' && enterToRestart && !e.repeat) {
        const focused = document.activeElement;
        // Ein fokussierter Knopf/Link behält Enter – auch ein Notausstieg
        // außerhalb des Dialogs (z. B. „Vollbild beenden“).
        const onControl = focused && (
          (focused !== dialog && dialog.contains(focused)
            && (focused.tagName === 'BUTTON' || focused.tagName === 'A'))
          || keepActive.indexOf(focused) !== -1
        );
        if (!onControl) {
          e.preventDefault();
          e.stopPropagation();
          primaryEl.click();
          return;
        }
      }
      if (e.key !== 'Tab') return;
      const items = focusables();
      if (!items.length) {
        e.preventDefault();
        dialog.focus();
        return;
      }
      const first = items[0];
      const last = items[items.length - 1];
      const current = document.activeElement;
      const currentIndex = items.indexOf(current);
      if (e.shiftKey) {
        if (currentIndex === 0 || (currentIndex === -1 && (current === dialog || !dialog.contains(current)))) {
          e.preventDefault();
          last.focus();
        } else if (currentIndex > 0) {
          e.preventDefault();
          items[currentIndex - 1].focus();
        }
      } else if (currentIndex === items.length - 1) {
        e.preventDefault();
        first.focus();
      } else if (currentIndex === -1 && !dialog.contains(current)) {
        e.preventDefault();
        first.focus();
      }
    }

    active = { backdrop: backdrop, close: close };
    document.body.style.overflow = 'hidden';
    setBackgroundInert(backdrop, true, inerted);
    document.addEventListener('keydown', onKey, true);
    ensureLiveRegion().textContent = titleEl.textContent + '. ' + (opts.subtitle || '');

    // Der Dialog selbst wird fokussiert, damit Screenreader Titel und Struktur
    // vorlesen – ohne einen Action-Button zu überspringen. Synchron, damit das
    // auch in einem Hintergrund-Tab ohne nächsten Frame funktioniert.
    dialog.focus({ preventScroll: true });
    requestAnimationFrame(function () {
      if (active && active.backdrop === backdrop) dialog.focus({ preventScroll: true });
    });

    return { close: close };
  }

  const GameResult = {
    show: show,
    hide: function () {
      // Der kurze Ergebnis-Hinweis bleibt beim Start der nächsten Runde noch
      // sichtbar und räumt sich selbst auf.
      cancelQuickStart();
      if (active) active.close(false);
    },
    quickNext: quickNext,
    cancelQuickStart: cancelQuickStart,
    isOpen: function () { return !!active; },
    rewardHtml: rewardHtml,
    guestNote: guestNote,
    rankUrl: rankUrl,
    dailyUrl: dailyUrl,
    weekUrl: weekUrl,
  };

  if (window.__GAME_RESULT_TEST__) {
    GameResult.__test = {
      quickStartAllowed: quickStartAllowed,
      quickNext: quickNext,
      cancelQuickStart: cancelQuickStart,
    };
  }

  window.GameResult = GameResult;
  window.Platform.gameResult = GameResult;
})();
