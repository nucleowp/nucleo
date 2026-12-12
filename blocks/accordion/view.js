// Accordion nc/accordion: con collapseBelow dal breakpoint in su tutti i pannelli sono aperti.
// Sotto la soglia l'accordion funziona come sempre, con lo stato iniziale di ogni pannello.
// setup(accordion, win) collega un accordion ed espone la sua API; init li collega tutti.
(function () {
  'use strict';

  // Larghezze di collapseBelow, come i breakpoint di nc/menu.
  const BREAKPOINTS = { md: 768, lg: 1024, xl: 1920 };

  // Emette un evento dell'accordion; restituisce false se un before* è stato annullato. Senza dispatchEvent (DOM minimi) non emette.
  const emit = (root, name, detail, cancelable) => typeof root.dispatchEvent !== 'function'
    || root.dispatchEvent(new CustomEvent(name, { bubbles: true, cancelable: !!cancelable, detail: detail || {} }));

  function setup(accordion, win) {
    const items = [...accordion.querySelectorAll(':scope > .nc-accordion__item')];
    const name = Object.keys(BREAKPOINTS)
      .find((bp) => accordion.classList.contains('nc-accordion--collapse-' + bp));
    const query = name ? win.matchMedia('(min-width: ' + BREAKPOINTS[name] + 'px)') : null;
    const initial = items.map((item) => item.open);
    const locked = () => query !== null && query.matches;

    // Pannelli che apply() ha cambiato: il loro toggle non è un'azione dell'utente e non emette.
    const applied = new Set();

    const apply = () => {
      items.forEach((item, i) => {
        const open = query.matches ? true : initial[i];
        if (item.open === open) return;
        applied.add(item);
        item.open = open;
      });
    };

    // Sopra il breakpoint il summary non apre né chiude, anche da tastiera. Altrove emette il before* e può annullare.
    items.forEach((item, i) => {
      item.querySelector(':scope > summary').addEventListener('click', (event) => {
        if (locked() || !emit(accordion, item.open ? 'nc-accordion:beforeclose' : 'nc-accordion:beforeopen', { index: i }, true)) {
          event.preventDefault();
        }
      });
    });

    if (query) {
      apply();
      query.addEventListener('change', apply);
    }

    // Apre o chiude il pannello i; l'evento after arriva dal listener toggle, dopo il cambio nativo.
    const setOpen = (i, open) => {
      const item = items[i];
      if (!item || locked() || item.open === open) return false;
      if (!emit(accordion, open ? 'nc-accordion:beforeopen' : 'nc-accordion:beforeclose', { index: i }, true)) return false;
      item.open = open;
      return true;
    };

    // Il toggle non risale l'albero: si ascolta in fase di cattura sull'accordion.
    accordion.addEventListener('toggle', (event) => {
      const i = items.indexOf(event.target);
      if (i < 0 || applied.delete(event.target)) return;
      emit(accordion, items[i].open ? 'nc-accordion:open' : 'nc-accordion:close', { index: i });
    }, true);

    accordion.ncAccordion = {
      open: (i) => setOpen(i, true),
      close: (i) => setOpen(i, false),
      toggle: (i) => setOpen(i, !(items[i] && items[i].open)),
      isOpen: (i) => Boolean(items[i] && items[i].open),
    };
    emit(accordion, 'nc-accordion:ready', {});
  }

  const api = { setup };

  function init() {
    for (const accordion of document.querySelectorAll('.nc-accordion')) setup(accordion, window);
  }

  if (typeof module !== 'undefined') module.exports = api;
  if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
  }
})();
