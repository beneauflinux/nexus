/* NEXUS Arcade – Vorschau des eigenen Profils im Editor
   ----------------------------------------------------------------------------
   Zeigt den Profilkopf so, wie andere ihn sehen: Avatar mit Rahmen und Farbe,
   Profil-Banner über der Karte, Theme, Deko, Name mit Namenseffekt, Titel,
   Lieblingsspiel-Pin und Trophäen-Vitrine. Beim Auswählen im Editor
   aktualisiert dieses Skript die Vorschau sofort, noch bevor der Server die
   Auswahl speichert. Die Trophäen-Auswahl meldet Änderungen über das Ereignis
   nexus:trophy-change. */
(function (root) {
  'use strict';

  /** Sichtbare Erfolgs-IDs in Platz-Reihenfolge; Lücken und Doppel fallen weg. */
  function previewSlots(slots) {
    var out = [];
    if (!slots) return out;
    for (var i = 0; i < slots.length && i < 3; i++) {
      var id = parseInt(slots[i], 10);
      if (id > 0 && out.indexOf(id) === -1) out.push(id);
    }
    return out;
  }

  /** Klassen der Vorschau-Hülle: Theme, Banner und Deko wie auf der Profilseite. */
  function viewClasses(themeClass, decorClass, bannerClass) {
    return 'profile-view pe-preview-view'
      + (themeClass ? ' has-theme ' + themeClass : '')
      + (bannerClass ? ' has-banner' : '')
      + (decorClass ? ' has-decor' : '');
  }

  /** Klassen des Bannerstreifens: Grundklassen, Motiv und leere Vorschau. */
  function bannerClasses(bannerClass) {
    return 'profile-banner pe-pv-banner' + (bannerClass ? ' ' + bannerClass : ' pe-pv-banner-empty');
  }

  /** Klassen des Avatars: Farbe, Rahmen und Vorschau-Markierung. */
  function avatarClasses(preset, frameClass) {
    return 'avatar ' + (preset || 'a1') + (frameClass ? ' ' + frameClass : '') + ' pe-pv-avatar';
  }

  /** Klassen der Vitrine: Grundklassen plus Stil (Glas, Gold, Neon …). */
  function trophyClasses(styleClass) {
    return 'profile-trophies pe-pv-trophies' + (styleClass ? ' ' + styleClass : '');
  }

  /** Text des Lieblingsspiel-Pins: eigene Auswahl oder automatisch (0). */
  function pinLabel(value, optionLabel, autoName) {
    if (String(value) === '0' || !optionLabel) return autoName || 'Lieblingsspiel';
    return optionLabel;
  }

  function classStartingWith(el, prefix) {
    if (!el || !el.classList) return '';
    for (var i = 0; i < el.classList.length; i++) {
      var cls = el.classList[i];
      if (cls.indexOf(prefix) === 0) return cls;
    }
    return '';
  }

  function init() {
    var rootEl = document.querySelector('[data-profile-preview]');
    if (!rootEl || rootEl.getAttribute('data-preview-ready') === '1') return;
    var overlay = document.getElementById('profile-edit');
    var viewEl = rootEl.querySelector('[data-preview-view]');
    var bannerEl = rootEl.querySelector('[data-preview-banner]');
    var decorEl = rootEl.querySelector('[data-preview-decor]');
    var avatarEl = rootEl.querySelector('[data-preview-avatar-el]');
    var nameEl = rootEl.querySelector('[data-preview-name]');
    var titleEl = rootEl.querySelector('[data-preview-title]');
    var pinRow = rootEl.querySelector('[data-preview-pin-row]');
    var pinText = rootEl.querySelector('[data-preview-pin-text]');
    var trophiesEl = rootEl.querySelector('[data-preview-trophies]');
    var trophyList = rootEl.querySelector('[data-preview-trophy-list]');
    if (!viewEl || !bannerEl || !decorEl || !avatarEl || !nameEl || !titleEl || !pinRow || !pinText || !trophiesEl || !trophyList) return;
    rootEl.setAttribute('data-preview-ready', '1');
    var pinSelect = overlay ? overlay.querySelector('[data-preview-pin-select]') : null;
    var autoName = rootEl.getAttribute('data-preview-auto-game') || 'Lieblingsspiel';

    var state = {
      avatar: rootEl.getAttribute('data-preview-avatar') || 'a1',
      frame: rootEl.getAttribute('data-preview-frame') || '',
      theme: classStartingWith(viewEl, 'theme-'),
      banner: bannerEl.hidden ? '' : classStartingWith(bannerEl, 'banner-'),
      decor: decorEl.hidden ? '' : classStartingWith(decorEl, 'decor-'),
      nameEffect: classStartingWith(nameEl, 'name-effect-'),
      pinVisible: !pinRow.hidden,
      pinName: rootEl.getAttribute('data-preview-pin-name') || autoName
    };

    function applyView() {
      viewEl.className = viewClasses(state.theme, state.decor, state.banner);
      bannerEl.hidden = state.banner === '';
      bannerEl.className = bannerClasses(state.banner);
      decorEl.hidden = state.decor === '';
      decorEl.className = 'profile-decor' + (state.decor ? ' ' + state.decor : '');
    }

    function setAvatar(preset) {
      if (preset) state.avatar = preset;
      avatarEl.className = avatarClasses(state.avatar, state.frame);
    }

    function setFrame(frameClass) {
      state.frame = frameClass || '';
      avatarEl.className = avatarClasses(state.avatar, state.frame);
    }

    function setTheme(themeClass) {
      state.theme = themeClass || '';
      applyView();
    }

    function setBanner(bannerClass) {
      state.banner = bannerClass || '';
      applyView();
    }

    function setDecor(decorClass) {
      state.decor = decorClass || '';
      applyView();
    }

    function setNameEffect(cls) {
      state.nameEffect = cls || '';
      nameEl.className = (state.nameEffect ? state.nameEffect + ' ' : '') + 'pe-pv-name';
    }

    function setTitle(text) {
      var value = text || '';
      titleEl.textContent = value;
      titleEl.hidden = value === '';
    }

    function setTrophyStyle(styleClass) {
      trophiesEl.className = trophyClasses(styleClass || '');
    }

    function setPin(visible, label) {
      state.pinVisible = !!visible;
      if (label !== undefined && label !== null && String(label) !== '') state.pinName = String(label);
      pinRow.hidden = !state.pinVisible;
      pinText.textContent = state.pinName;
    }

    function selectedPinName() {
      if (!pinSelect || !pinSelect.options || pinSelect.selectedIndex < 0) return state.pinName || autoName;
      var option = pinSelect.options[pinSelect.selectedIndex];
      return pinLabel(pinSelect.value, option ? option.textContent.trim() : '', autoName);
    }

    function cardModels() {
      var map = {};
      var section = document.getElementById('trophy-vitrine');
      if (!section) return map;
      var cards = section.querySelectorAll('[data-trophy-card]');
      for (var i = 0; i < cards.length; i++) {
        var id = parseInt(cards[i].getAttribute('data-id'), 10);
        if (!(id > 0)) continue;
        map[id] = {
          name: cards[i].getAttribute('data-name') || '',
          icon: cards[i].getAttribute('data-icon') || '',
          game: cards[i].getAttribute('data-game') || '',
          date: cards[i].getAttribute('data-date') || '',
          rare: cards[i].getAttribute('data-rare') === '1'
        };
      }
      return map;
    }

    function span(className, text) {
      var node = document.createElement('span');
      if (className) node.className = className;
      if (text !== undefined && text !== null) node.textContent = String(text);
      return node;
    }

    function renderTrophies(slots) {
      var models = cardModels();
      while (trophyList.firstChild) trophyList.removeChild(trophyList.firstChild);
      var shown = 0;
      previewSlots(slots).forEach(function (id) {
        var item = models[id];
        if (!item) return;
        var li = document.createElement('li');
        li.className = 'pe-pv-trophy';
        var inner = span('pe-pv-trophy-inner');
        var emblem = span('trophy-emblem pe-pv-emblem');
        emblem.setAttribute('aria-hidden', 'true');
        if (window.Platform && typeof Platform.achievementIconHtml === 'function') {
          emblem.innerHTML = Platform.achievementIconHtml(item.icon, 18);
        }
        inner.appendChild(emblem);
        var text = span('pe-pv-trophy-text');
        var name = document.createElement('strong');
        name.className = 'pe-pv-trophy-name';
        name.textContent = item.name;
        text.appendChild(name);
        text.appendChild(span('pe-pv-trophy-game', item.game + (item.date ? ' · ' + item.date : '')));
        if (item.rare) text.appendChild(span('trophy-rare pe-pv-rare', 'Selten'));
        inner.appendChild(text);
        li.appendChild(inner);
        trophyList.appendChild(li);
        shown++;
      });
      trophiesEl.hidden = shown === 0;
    }

    document.addEventListener('click', function (event) {
      var target = event.target && event.target.closest
        ? event.target.closest('[data-preview-avatar], [data-preview-equip], [data-preview-clear], [data-preview-pin]')
        : null;
      if (!target || !rootEl.ownerDocument.contains(target)) return;
      if (target.hasAttribute('data-preview-avatar')) {
        setAvatar(target.getAttribute('data-preview-avatar'));
        return;
      }
      if (target.hasAttribute('data-preview-equip')) {
        var slot = target.getAttribute('data-preview-equip');
        var cls = target.getAttribute('data-preview-class') || '';
        if (slot === 'avatar_frame') setFrame(cls);
        else if (slot === 'profile_theme') setTheme(cls);
        else if (slot === 'profile_banner') setBanner(cls);
        else if (slot === 'profile_decor') setDecor(cls);
        else if (slot === 'name_effect') setNameEffect(cls);
        else if (slot === 'title') setTitle(target.getAttribute('data-preview-title') || '');
        else if (slot === 'trophy_style') setTrophyStyle(cls);
        return;
      }
      if (target.hasAttribute('data-preview-clear')) {
        var clearSlot = target.getAttribute('data-preview-clear');
        if (clearSlot === 'avatar_frame') setFrame('');
        else if (clearSlot === 'profile_theme') setTheme('');
        else if (clearSlot === 'profile_banner') setBanner('');
        else if (clearSlot === 'profile_decor') setDecor('');
        else if (clearSlot === 'name_effect') setNameEffect('');
        else if (clearSlot === 'title') setTitle('');
        else if (clearSlot === 'trophy_style') setTrophyStyle('');
        return;
      }
      if (target.hasAttribute('data-preview-pin')) {
        var on = target.getAttribute('data-preview-pin') === 'on';
        setPin(on, on ? selectedPinName() : state.pinName);
      }
    });

    document.addEventListener('change', function (event) {
      var target = event.target;
      if (target && target.matches && target.matches('[data-preview-pin-select]')) {
        setPin(state.pinVisible, selectedPinName());
      }
    });

    document.addEventListener('nexus:trophy-change', function (event) {
      if (event.detail && event.detail.slots) renderTrophies(event.detail.slots);
    });
  }

  if (typeof window !== 'undefined') {
    window.NexusProfilePreview = {
      previewSlots: previewSlots,
      viewClasses: viewClasses,
      bannerClasses: bannerClasses,
      avatarClasses: avatarClasses,
      trophyClasses: trophyClasses,
      pinLabel: pinLabel
    };
  }
  if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
  }
})(typeof window !== 'undefined' ? window : this);
