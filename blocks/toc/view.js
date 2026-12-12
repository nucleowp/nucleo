// Indice nc/toc: evidenzia la voce della sezione corrente mentre si scorre la pagina.
// setup(root, win) collega un .nc-toc; init li collega tutti.
(function () {
  'use strict';

  // Sezione corrente: l'ultima il cui top è sopra questa frazione dell'altezza della finestra.
  const LINE = 0.3;

  // Indice della voce corrente dai top dei target. Senza target -1; in fondo alla pagina l'ultima.
  function pickCurrent(tops, viewportHeight, atBottom) {
    if (tops.length === 0) return -1;
    if (atBottom) return tops.length - 1;
    const line = viewportHeight * LINE;
    let current = 0;
    tops.forEach((top, i) => {
      if (top <= line) current = i;
    });
    return current;
  }

  // Elemento da marcare: il primo antenato del link (o il link stesso) con una classe nc-, senza uscire dal toc.
  function itemOf(link, toc) {
    for (let el = link; el && el !== toc; el = el.parentElement) {
      if (Array.from(el.classList).some((c) => c.startsWith('nc-'))) return el;
    }
    return link;
  }

  // Emette un evento sul root; false se un listener lo ha annullato.
  function emit(root, name, detail, cancelable) {
    return root.dispatchEvent(new CustomEvent(name, { bubbles: true, cancelable: !!cancelable, detail: detail || {} }));
  }

  function setup(root, win) {
    const doc = root.ownerDocument;
    let entries = [];
    let index = -1;

    const collect = () => {
      entries = [];
      for (const link of root.querySelectorAll('a[href^="#"]')) {
        const target = doc.getElementById(link.getAttribute('href').slice(1));
        if (target) entries.push({ link, item: itemOf(link, root), target });
      }
    };

    // notify: emette nc-toc:change solo se la voce corrente è cambiata.
    const update = (notify) => {
      const atBottom = win.innerHeight + win.scrollY >= doc.documentElement.scrollHeight - 2;
      const tops = entries.map((e) => e.target.getBoundingClientRect().top);
      const current = pickCurrent(tops, win.innerHeight, atBottom);
      const previous = index;
      index = current;
      entries.forEach((e, i) => {
        const on = i === current;
        e.item.classList.toggle('is-current', on);
        if (on) e.link.setAttribute('aria-current', 'true');
        else e.link.removeAttribute('aria-current');
      });
      if (notify && current !== previous) {
        emit(root, 'nc-toc:change', { index: current, id: current >= 0 ? entries[current].target.id : '' });
      }
    };

    // Un solo aggiornamento per frame, anche con scroll continuo.
    let frame = 0;
    const schedule = () => {
      if (frame) return;
      frame = win.requestAnimationFrame(() => {
        frame = 0;
        update(true);
      });
    };

    // Ascoltatori di scroll e resize: aggiunti una sola volta, e solo se ci sono voci da evidenziare.
    let listening = false;
    const listen = () => {
      if (listening || entries.length === 0) return;
      listening = true;
      win.addEventListener('scroll', schedule, { passive: true });
      win.addEventListener('resize', schedule);
    };

    collect();
    listen();
    update(false);
    root.ncToc = {
      current: () => index,
      refresh: () => {
        collect();
        listen();
        update(true);
      },
    };
    emit(root, 'nc-toc:ready', {}, false);
    return root.ncToc;
  }

  const api = { pickCurrent, setup };

  function init() {
    for (const root of document.querySelectorAll('.nc-toc')) setup(root, window);
  }

  if (typeof module !== 'undefined') module.exports = api;
  if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
  }
})();
