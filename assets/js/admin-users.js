(() => {
  const buttons = Array.from(document.querySelectorAll('[data-reset-cooldown]'));
  if (!buttons.length) return;

  const deadlines = new Map(buttons.map((button) => {
    const seconds = Number.parseInt(button.dataset.resetCooldown || '0', 10);
    const deadline = Number.isFinite(seconds) && seconds > 0 ? Date.now() + seconds * 1000 : 0;
    return [button, deadline];
  }));

  const update = () => {
    let active = false;
    buttons.forEach((button) => {
      const deadline = deadlines.get(button) || 0;
      const left = deadline > 0 ? Math.max(0, Math.ceil((deadline - Date.now()) / 1000)) : 0;
      const label = button.querySelector('[data-reset-label]');
      if (left <= 0) {
        button.disabled = false;
        button.title = 'Tageslimit für heute zurücksetzen';
        if (label) label.textContent = 'Zurücksetzen';
        return;
      }
      active = true;
      button.disabled = true;
      button.title = `Bitte warte ${left} Sekunden`;
      if (label) label.textContent = `Warte ${left} s`;
    });
    return active;
  };

  let timer = null;
  if (update()) {
    timer = setInterval(() => {
      if (!update() && timer) {
        clearInterval(timer);
        timer = null;
      }
    }, 1000);
  }

  // Die Bestätigung läuft inline am Formular (funktioniert auch ohne diese
  // Datei). Hier wird nur der zweite Klick während des Absendens verhindert.
  document.addEventListener('submit', (event) => {
    if (event.defaultPrevented) return;
    const form = event.target.closest('form[data-confirm]');
    if (!form) return;
    const button = form.querySelector('button[type="submit"]');
    if (button) button.disabled = true;
  });
})();
