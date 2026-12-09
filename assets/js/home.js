/**
 * NEXUS Arcade – Hero-Rotation auf der Startseite
 * ===============================================
 * Die fünf meistgespielten Spiele liegen als Platten übereinander. Alle
 * 5,5 Sekunden blendet dieses Skript die nächste ein. Punkte springen direkt
 * zu einer Platte; "Pause" hält die Rotation an.
 *
 * Die Rotation ruht, solange der Zeiger auf dem Block ist, ein Element darin
 * den Fokus hat oder der Tab im Hintergrund liegt. Wer weniger Bewegung
 * möchte (prefers-reduced-motion), bekommt keine automatische Rotation.
 */
(function () {
  'use strict';

  const root = document.querySelector('[data-hero-rotation]');
  if (!root) return;

  const slides = Array.prototype.slice.call(root.querySelectorAll('[data-hero-slide]'));
  const dots = Array.prototype.slice.call(root.querySelectorAll('[data-hero-dot]'));
  if (slides.length < 2) return;

  const pauseBtn = root.querySelector('[data-hero-pause]');
  const INTERVAL = 5500;
  const reduceMotion = window.matchMedia
    ? window.matchMedia('(prefers-reduced-motion: reduce)').matches
    : false;

  let index = 0;
  let timer = null;
  let paused = false;
  let hover = false;
  let focus = false;

  function render(next) {
    index = (next + slides.length) % slides.length;
    slides.forEach(function (slide, i) {
      slide.classList.toggle('is-active', i === index);
      slide.setAttribute('aria-hidden', i === index ? 'false' : 'true');
    });
    dots.forEach(function (dot, i) {
      dot.classList.toggle('is-active', i === index);
      dot.setAttribute('aria-current', i === index ? 'true' : 'false');
    });
  }

  function stop() {
    if (timer !== null) {
      clearInterval(timer);
      timer = null;
    }
  }

  function canRun() {
    return !reduceMotion && !paused && !hover && !focus && !document.hidden;
  }

  function sync() {
    stop();
    if (canRun()) {
      timer = setInterval(function () {
        render(index + 1);
      }, INTERVAL);
    }
  }

  function setPaused(next) {
    paused = next;
    if (pauseBtn) {
      pauseBtn.textContent = paused ? 'Weiter' : 'Pause';
      pauseBtn.setAttribute('aria-pressed', paused ? 'true' : 'false');
      pauseBtn.setAttribute('aria-label', paused ? 'Rotation fortsetzen' : 'Rotation pausieren');
    }
    sync();
  }

  root.classList.add('is-live');

  dots.forEach(function (dot, i) {
    dot.addEventListener('click', function () {
      render(i);
      sync();
    });
  });

  if (pauseBtn) {
    if (reduceMotion) {
      pauseBtn.hidden = true;
    } else {
      pauseBtn.addEventListener('click', function () {
        setPaused(!paused);
      });
    }
  }

  root.addEventListener('mouseenter', function () {
    hover = true;
    sync();
  });
  root.addEventListener('mouseleave', function () {
    hover = false;
    sync();
  });
  root.addEventListener('focusin', function () {
    focus = true;
    sync();
  });
  root.addEventListener('focusout', function (event) {
    if (!root.contains(event.relatedTarget)) {
      focus = false;
      sync();
    }
  });
  document.addEventListener('visibilitychange', sync);

  sync();
})();
