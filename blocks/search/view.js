// Ricerca: pulsante di svuotamento e form. Il root è il form (o il contenitore del pulsante se non c'è form).
(function () {
  'use strict';

  // Emette un evento sul root; false se un listener lo ha annullato.
  function emit(root, name, detail, cancelable) {
    return root.dispatchEvent(new CustomEvent(name, { bubbles: true, cancelable: !!cancelable, detail: detail || {} }));
  }

  function setup(root) {
    const input = root.querySelector('.nc-search__field');
    if (!input) {
      return null;
    }
    const clear = root.querySelector('.nc-search__clear');

    // Il pulsante di svuotamento compare solo se il campo ha testo.
    const sync = () => {
      if (clear) clear.hidden = input.value === '';
    };
    const clearValue = () => {
      if (input.value === '') return false;
      input.value = '';
      input.focus();
      input.dispatchEvent(new Event('input', { bubbles: true }));
      emit(root, 'nc-search:clear', {});
      return true;
    };
    input.addEventListener('input', sync);
    if (clear) clear.addEventListener('click', clearValue);
    sync();

    // Invio: beforesubmit annullabile; poi, nei form data-navigate, si va alla pagina corrente con il parametro aggiornato.
    if (root.tagName === 'FORM') {
      root.addEventListener('submit', (event) => {
        if (!emit(root, 'nc-search:beforesubmit', { value: input.value }, true)) {
          event.preventDefault();
          return;
        }
        if (!root.hasAttribute('data-navigate') || !input.name) {
          return;
        }

        event.preventDefault();
        const url = new URL(location.href);
        // resetFilters: un testo diverso toglie i filtri delle collezioni comandate; il nome vale con e senza [].
        if (root.hasAttribute('data-reset-filters') && input.value.trim() !== (url.searchParams.get(input.name) || '').trim()) {
          for (const name of root.getAttribute('data-reset-filters').split(' ').filter(Boolean)) {
            for (const key of Array.from(url.searchParams.keys())) {
              if (key.replace(/\[\d*\]$/, '') === name) url.searchParams.delete(key);
            }
          }
        }
        if (input.value === '') {
          url.searchParams.delete(input.name);
        } else {
          url.searchParams.set(input.name, input.value);
        }
        location.assign(url.href);
      });
      // Tornando alla pagina il browser rimette il testo digitato prima di lasciarla: vale quello dell'indirizzo.
      if (root.hasAttribute('data-navigate') && input.name) {
        window.addEventListener('pageshow', (event) => {
          const entry = performance.getEntriesByType('navigation')[0];
          if (!event.persisted && !(entry && entry.type === 'back_forward')) return;
          input.value = new URL(location.href).searchParams.get(input.name) || '';
          sync();
        });
      }
    }

    root.ncSearch = {
      value: () => input.value,
      set: (text) => {
        input.value = String(text);
        input.dispatchEvent(new Event('input', { bubbles: true }));
        return true;
      },
      clear: clearValue,
      submit: () => {
        if (root.tagName !== 'FORM') return false;
        root.requestSubmit();
        return true;
      },
    };
    emit(root, 'nc-search:ready', {}, false);
    return root.ncSearch;
  }

  // Root: ogni form con data-navigate o con un pulsante di svuotamento; senza .nc-search, il contenitore del pulsante.
  const roots = new Set();
  for (const clear of document.querySelectorAll('.nc-search__clear')) {
    roots.add(clear.closest('.nc-search') || clear.parentElement);
  }
  // Ogni form nc-search espone l'API, anche senza pulsante di svuotamento né data-navigate.
  for (const form of document.querySelectorAll('form.nc-search, form[data-navigate]')) {
    roots.add(form);
  }
  if (typeof module !== 'undefined') module.exports = { setup };
  for (const root of roots) {
    if (root) setup(root);
  }
})();
