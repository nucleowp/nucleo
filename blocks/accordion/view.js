// Accordion nc/accordion con collapseBelow: dal breakpoint in su tutti i pannelli sono aperti.
// Sotto la soglia l'accordion funziona come sempre, con lo stato iniziale di ogni pannello.
// Senza la classe nc-accordion--collapse-* non fa nulla. setup(accordion, win) collega un accordion; init li collega tutti.
(function () {
  'use strict';

  // Larghezze di collapseBelow, come i breakpoint di nc/menu.
  const BREAKPOINTS = { md: 768, lg: 1024, xl: 1920 };

  function setup(accordion, win) {
    const name = Object.keys(BREAKPOINTS)
      .find((bp) => accordion.classList.contains('nc-accordion--collapse-' + bp));
    if (!name) return;

    const query = win.matchMedia('(min-width: ' + BREAKPOINTS[name] + 'px)');
    const items = [...accordion.querySelectorAll(':scope > .nc-accordion__item')];
    const initial = items.map((item) => item.open);

    const apply = () => {
      items.forEach((item, i) => {
        item.open = query.matches ? true : initial[i];
      });
    };

    // Sopra il breakpoint il summary non apre né chiude, anche da tastiera.
    for (const item of items) {
      item.querySelector(':scope > summary').addEventListener('click', (event) => {
        if (query.matches) event.preventDefault();
      });
    }

    apply();
    query.addEventListener('change', apply);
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
