// Menu nc/menu: pannello off-canvas e sottomenu a tendina.
// Senza JavaScript il menu resta un elenco di link. setup(nav, doc, win) collega un menu; init li collega tutti.
(function () {
  'use strict';

  // Larghezza sotto la quale l'off-canvas è attivo, per classe nc-menu--bp-*.
  const BREAKPOINTS = { none: 768, lg: 1024, xl: 1920 };

  // Indice successivo con ciclo, avanti o indietro. Con count 0 restituisce -1.
  function nextFocus(count, index, backwards) {
    if (count <= 0) return -1;
    if (backwards) return index <= 0 ? count - 1 : index - 1;
    return (index + 1) % count;
  }

  // Vero se il menu è off-canvas e la larghezza è sotto la soglia della sua classe bp.
  function isOffcanvasActive(nav, width) {
    if (!nav.classList.contains('nc-menu--offcanvas')) return false;
    let bp = 'none';
    if (nav.classList.contains('nc-menu--bp-xl')) bp = 'xl';
    else if (nav.classList.contains('nc-menu--bp-lg')) bp = 'lg';
    return width < BREAKPOINTS[bp];
  }

  // Emette un evento del menu; restituisce false se un before* è stato annullato. Senza dispatchEvent (DOM minimi) non emette.
  const emit = (root, name, detail, cancelable) => typeof root.dispatchEvent !== 'function'
    || root.dispatchEvent(new CustomEvent(name, { bubbles: true, cancelable: !!cancelable, detail: detail || {} }));

  const isOpen = (el) => el.classList.contains('is-open');
  const none = () => false;

  function setupOffcanvas(nav, doc, win) {
    const toggle = nav.querySelector('.nc-menu__toggle');
    const list = nav.querySelector('.nc-menu__list');
    if (!toggle || !list) return null;

    // Il pannello si abilita subito; l'animazione parte dal frame successivo, così non scorre al caricamento.
    nav.classList.add('is-ready');
    // Lettura che applica subito lo stato chiuso: senza, il pannello già dipinto sfuma via al caricamento.
    void nav.offsetWidth;
    win.requestAnimationFrame(() => nav.classList.add('is-animated'));

    // Pannello a tendina: scende sotto la barra, cioè sotto l'header (o sotto il menu se non c'è header).
    const dropdownPanel = nav.classList.contains('nc-menu--mobile-dropdown');
    const setTop = () => {
      const bar = nav.closest('header') || nav;
      nav.style.setProperty('--nc-menu-top', `${bar.getBoundingClientRect().bottom}px`);
    };

    // Elementi del focus trap: il toggle, poi link e pulsanti visibili del pannello.
    const focusables = () => [toggle, ...list.querySelectorAll('a[href], button')]
      .filter((el) => el.getClientRects().length > 0);

    // Apre o chiude il pannello; false se è già nello stato richiesto o un before* è stato annullato.
    const setOpen = (open) => {
      if (isOpen(nav) === open || !emit(nav, open ? 'nc-menu:beforeopen' : 'nc-menu:beforeclose', { submenu: null }, true)) return false;
      if (open && dropdownPanel) setTop();
      nav.classList.toggle('is-open', open);
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
      const locked = doc.querySelector('.nc-menu--offcanvas.is-open') !== null;
      doc.documentElement.classList.toggle('nc-menu-locked', locked);
      emit(nav, open ? 'nc-menu:open' : 'nc-menu:close', { submenu: null });
      return true;
    };

    // Apertura del pannello: il focus va al primo link.
    const openPanel = () => {
      if (!setOpen(true)) return false;
      const first = list.querySelector('a[href]');
      if (first) first.focus();
      return true;
    };

    toggle.addEventListener('click', () => (isOpen(nav) ? setOpen(false) : openPanel()));

    // Un link (anche ad ancora) dentro il pannello aperto lo chiude.
    list.addEventListener('click', (event) => {
      if (isOpen(nav) && event.target.closest('a[href]')) setOpen(false);
    });

    doc.addEventListener('keydown', (event) => {
      if (!isOpen(nav)) return;
      if (event.key === 'Escape') {
        setOpen(false);
        toggle.focus();
        return;
      }
      if (event.key === 'Tab') {
        const items = focusables();
        const next = nextFocus(items.length, items.indexOf(doc.activeElement), event.shiftKey);
        if (next < 0) return;
        event.preventDefault();
        items[next].focus();
      }
    });

    doc.addEventListener('click', (event) => {
      if (isOpen(nav) && !nav.contains(event.target)) setOpen(false);
    });

    win.addEventListener('resize', () => {
      if (isOpen(nav) && !isOffcanvasActive(nav, win.innerWidth)) setOpen(false);
      if (isOpen(nav) && dropdownPanel) setTop();
    });

    return { open: openPanel, close: () => setOpen(false), isOpen: () => isOpen(nav) };
  }

  // Sottomenu a tendina: aperta da hover, focus o clic (is-open). is-closed la tiene chiusa finché non si esce.
  // i è l'indice del sottomenu tra quelli del menu.
  function setupDropdown(toggle, nav, doc, i) {
    const item = toggle.closest('.nc-menu__item');
    if (!item) return null;

    let hover = false;
    let within = false;

    const sync = () => {
      const expanded = isOpen(item) || (!item.classList.contains('is-closed') && (hover || within));
      toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
    };

    // Apre o chiude la tendina e ne dà notizia; closed segna la chiusura come is-closed. False se nulla cambia.
    const setSub = (open, closed) => {
      if (isOpen(item) === open || !emit(nav, open ? 'nc-menu:beforeopen' : 'nc-menu:beforeclose', { submenu: i }, true)) return false;
      item.classList.toggle('is-open', open);
      item.classList.toggle('is-closed', !open && closed);
      sync();
      emit(nav, open ? 'nc-menu:open' : 'nc-menu:close', { submenu: i });
      return true;
    };

    toggle.addEventListener('click', () => setSub(!isOpen(item), true));

    item.addEventListener('mouseenter', () => {
      hover = true;
      sync();
    });

    item.addEventListener('mouseleave', () => {
      hover = false;
      item.classList.remove('is-closed');
      sync();
    });

    item.addEventListener('focusin', () => {
      within = true;
      sync();
    });

    item.addEventListener('focusout', (event) => {
      if (item.contains(event.relatedTarget)) return;
      within = false;
      setSub(false, false);
      item.classList.remove('is-closed');
      sync();
    });

    // Esc su una tendina aperta la chiude e riporta il focus al suo pulsante.
    // Con il pannello off-canvas aperto le tendine sono annidate e Esc chiude il pannello.
    item.addEventListener('keydown', (event) => {
      if (event.key !== 'Escape' || nav.classList.contains('is-open')) return;
      if (toggle.getAttribute('aria-expanded') !== 'true') return;
      if (!item.contains(doc.activeElement)) return;
      event.stopPropagation();
      // Tendina aperta da clic o hover annullata da before*: resta aperta, senza is-closed.
      if (!setSub(false, true) && isOpen(item)) return;
      item.classList.add('is-closed');
      sync();
      toggle.focus();
    });

    // Clic fuori dal menu: chiude le tendine aperte dal clic e marca chiuse quelle aperte dal focus.
    doc.addEventListener('click', (event) => {
      if (nav.contains(event.target)) return;
      // Se before* annulla la chiusura di una tendina aperta, non la tocca.
      if (!setSub(false, within) && isOpen(item)) return;
      if (within) item.classList.add('is-closed');
      sync();
    });

    return { open: () => setSub(true, false), close: () => setSub(false, true) };
  }

  function setup(nav, doc, win) {
    const panel = (nav.classList.contains('nc-menu--offcanvas') && setupOffcanvas(nav, doc, win))
      || { open: none, close: none, isOpen: none };
    const subs = [...nav.querySelectorAll('.nc-menu__sub-toggle')]
      .map((toggle, i) => setupDropdown(toggle, nav, doc, i) || { open: none, close: none });
    nav.ncMenu = {
      open: panel.open,
      close: panel.close,
      toggle: () => (panel.isOpen() ? panel.close() : panel.open()),
      isOpen: panel.isOpen,
      openSubmenu: (i) => (Number.isInteger(i) && subs[i] ? subs[i].open() : false),
      closeSubmenu: (i) => (Number.isInteger(i) && subs[i] ? subs[i].close() : false),
    };
    emit(nav, 'nc-menu:ready', {});
  }

  const api = { nextFocus, isOffcanvasActive, setup };

  function init() {
    for (const nav of document.querySelectorAll('.nc-menu')) setup(nav, document, window);
  }

  if (typeof module !== 'undefined') module.exports = api;
  if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
  }
})();
