(function () {
  'use strict';

  var EMPTY_TEXT = 'Keine Artikel passen zur Suche.';

  function matches(text, query) {
    var q = String(query || '').trim().toLowerCase();
    if (q === '') return true;
    return String(text || '').toLowerCase().indexOf(q) !== -1;
  }

  function filterInventorySelect(select, query) {
    var visible = 0;
    var groups = select.querySelectorAll('optgroup');
    for (var g = 0; g < groups.length; g++) {
      var group = groups[g];
      var options = group.querySelectorAll('option');
      var groupVisible = 0;
      for (var o = 0; o < options.length; o++) {
        var option = options[o];
        var show = matches(option.textContent, query);
        option.hidden = !show;
        option.disabled = !show;
        if (show) groupVisible++;
      }
      group.hidden = groupVisible === 0;
      group.disabled = groupVisible === 0;
      visible += groupVisible;
    }
    var selected = select.options && select.selectedIndex >= 0
      ? select.options[select.selectedIndex]
      : null;
    if (selected && selected.disabled) select.value = '';
    return visible;
  }

  function init() {
    var search = document.getElementById('inventory-add-search');
    var select = document.getElementById('inventory-add-item');
    if (!search || !select) return;
    var empty = document.getElementById('inventory-admin-empty');
    var scope = document.getElementById('kosmetik') || document;
    var queryInputs = scope.querySelectorAll
      ? scope.querySelectorAll('input[name="inventory_q"]')
      : [];
    var form = select.form || (select.closest ? select.closest('form') : null);
    var submit = form ? form.querySelector('button[type="submit"]') : null;

    function apply() {
      var visible = filterInventorySelect(select, search.value);
      if (empty) empty.textContent = visible === 0 ? EMPTY_TEXT : '';
      if (submit) submit.disabled = visible === 0;
      for (var i = 0; i < queryInputs.length; i++) queryInputs[i].value = search.value;
    }

    search.addEventListener('input', apply);
    apply();
  }

  if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
  }
})();
