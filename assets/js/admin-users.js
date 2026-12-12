(() => {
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
