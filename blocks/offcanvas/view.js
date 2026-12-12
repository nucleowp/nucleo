// Off-canvas nc/offcanvas: il pulsante apre un pannello di dialogo laterale. Senza JavaScript il pannello resta nascosto.
// setup(root, doc) collega un blocco; init li collega tutti.
(function () {
  'use strict';

  // Indice successivo con ciclo, avanti o indietro. Con count 0 restituisce -1.
  function nextFocus(count, index, backwards) {
    if (count <= 0) return -1;
    if (backwards) return index <= 0 ? count - 1 : index - 1;
    return (index + 1) % count;
  }

  // Pannello nel top layer del browser: sta sopra qualunque z-index. Senza showPopover non fa nulla.
  function topLayer(panel, open) {
    if (!panel || typeof panel.showPopover !== 'function') return;
    if (open) {
      panel.setAttribute('popover', 'manual');
      panel.showPopover();
    } else {
      panel.hidePopover();
      panel.removeAttribute('popover');
    }
  }

  // Media query di inlineFrom, come nel CSS: da quella larghezza il pannello sta nel flusso e non è un dialogo.
  const INLINE_QUERIES = { md: '(min-width: 768px)', lg: '(min-width: 1024px)', xl: '(min-width: 1920px)' };

  // Emette un evento del blocco; restituisce false se un before* è stato annullato. Senza dispatchEvent (DOM minimi) non emette.
  const emit = (root, name, detail, cancelable) => typeof root.dispatchEvent !== 'function'
    || root.dispatchEvent(new CustomEvent(name, { bubbles: true, cancelable: !!cancelable, detail: detail || {} }));

  function setup(root, doc) {
    const trigger = root.querySelector('.nc-offcanvas__trigger');
    const panel = root.querySelector('.nc-offcanvas__panel');
    const backdrop = root.querySelector('.nc-offcanvas__backdrop');
    if (!trigger || !panel) return;

    const isOpen = () => root.classList.contains('is-open');

    // Punto di interruzione da nc-offcanvas--inline-{bp}; senza media query (o senza matchMedia) il pannello non è mai nel flusso.
    const bp = Object.keys(INLINE_QUERIES).find((name) => root.classList.contains('nc-offcanvas--inline-' + name));
    const win = doc.defaultView;
    const mql = bp && win && typeof win.matchMedia === 'function' ? win.matchMedia(INLINE_QUERIES[bp]) : null;
    const inline = () => mql !== null && mql.matches;

    // Ruolo di dialogo del pannello, da ripristinare quando esce da inlineFrom.
    const role = panel.getAttribute('role');
    const ariaModal = panel.getAttribute('aria-modal');

    // Elementi del focus trap: link, pulsanti e campi visibili del pannello.
    const focusables = () => [...panel.querySelectorAll('a[href], button, input, select, textarea')]
      .filter((el) => el.getClientRects().length > 0);

    // Apre o chiude il pannello; false se è già nello stato richiesto o un before* è stato annullato. In inlineFrom non si apre.
    const setOpen = (open) => {
      if (isOpen() === open || (open && inline()) || !emit(root, open ? 'nc-offcanvas:beforeopen' : 'nc-offcanvas:beforeclose', {}, true)) return false;
      root.classList.toggle('is-open', open);
      trigger.setAttribute('aria-expanded', open ? 'true' : 'false');
      panel.hidden = !open;
      if (backdrop) backdrop.hidden = !open;
      // Fondo prima del pannello: nel top layer vale l'ordine di apertura, il pannello resta sopra.
      if (backdrop) topLayer(backdrop, open);
      topLayer(panel, open);
      const locked = doc.querySelector('.nc-offcanvas.is-open') !== null;
      doc.documentElement.classList.toggle('nc-offcanvas-locked', locked);
      emit(root, open ? 'nc-offcanvas:open' : 'nc-offcanvas:close', {});
      return true;
    };

    // Apertura: il focus va al primo elemento del pannello, o al pannello se non ne ha.
    const open = () => {
      if (!setOpen(true)) return false;
      (focusables()[0] || panel).focus();
      return true;
    };

    // Chiusura: il focus torna al pulsante che ha aperto il pannello.
    const close = () => {
      if (!setOpen(false)) return false;
      trigger.focus();
      return true;
    };

    const toggle = () => (isOpen() ? close() : open());

    trigger.addEventListener('click', toggle);

    // Clic sul fondo oscurato: chiude il pannello.
    if (backdrop) backdrop.addEventListener('click', close);

    // Clic sul pulsante di chiusura nel pannello (anche sull'icona al suo interno): chiude come Esc.
    panel.addEventListener('click', (event) => {
      if (event.target.closest('.nc-offcanvas__close')) close();
    });

    doc.addEventListener('keydown', (event) => {
      if (!isOpen()) return;
      if (event.key === 'Escape') {
        close();
        return;
      }
      if (event.key === 'Tab') {
        const items = focusables();
        const next = nextFocus(items.length, items.indexOf(doc.activeElement), event.shiftKey);
        event.preventDefault();
        if (next < 0) panel.focus();
        else items[next].focus();
      }
    });

    // Nel flusso il pannello non è un dialogo: senza ruolo e chiuso. Fuori da inlineFrom si ripristina il ruolo originale.
    const syncInline = () => {
      if (inline()) {
        setOpen(false);
        panel.removeAttribute('role');
        panel.removeAttribute('aria-modal');
      } else {
        if (role !== null) panel.setAttribute('role', role);
        if (ariaModal !== null) panel.setAttribute('aria-modal', ariaModal);
      }
    };

    syncInline();
    if (mql) {
      if (typeof mql.addEventListener === 'function') mql.addEventListener('change', syncInline);
      else if (typeof mql.addListener === 'function') mql.addListener(syncInline);
    }

    root.ncOffcanvas = { open, close, toggle, isOpen };
    emit(root, 'nc-offcanvas:ready', {});
  }

  const api = { nextFocus, setup, topLayer };

  function init() {
    for (const root of document.querySelectorAll('.nc-offcanvas')) setup(root, document);
  }

  if (typeof module !== 'undefined') module.exports = api;
  if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
  }
})();
