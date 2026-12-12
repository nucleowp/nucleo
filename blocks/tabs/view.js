// Schede: click, frecce sinistra/destra e metodi goTo, next, prev, current. Senza questo script restano visibili tutti i pannelli.
(function () {
  'use strict';

  // Emette un evento sul root; false se un listener lo ha annullato.
  function emit(root, name, detail, cancelable) {
    return root.dispatchEvent(new CustomEvent(name, { bubbles: true, cancelable: !!cancelable, detail: detail || {} }));
  }

  function setup(root) {
    const tabs = [...root.querySelectorAll('[role="tab"]')];
    const panels = [...root.querySelectorAll('[role="tabpanel"]')];
    if (tabs.length === 0 || tabs.length !== panels.length) {
      return null;
    }

    root.classList.add('is-ready');

    let index = Math.max(0, tabs.findIndex((tab) => tab.getAttribute('aria-selected') === 'true'));
    const show = (next) => {
      tabs.forEach((tab, i) => {
        const active = i === next;
        tab.setAttribute('aria-selected', active ? 'true' : 'false');
        tab.tabIndex = active ? 0 : -1;
        panels[i].classList.toggle('is-active', active);
      });
      index = next;
    };
    show(index);

    // Click, frecce e metodi passano da qui: nessun evento se la scheda è già attiva.
    const goTo = (next, moveFocus) => {
      if (!Number.isInteger(next) || next < 0 || next >= tabs.length || next === index) {
        return false;
      }
      if (!emit(root, 'nc-tabs:beforechange', { index: next, previous: index }, true)) {
        return false;
      }
      const previous = index;
      show(next);
      if (moveFocus) {
        tabs[next].focus();
      }
      emit(root, 'nc-tabs:change', { index: next, previous }, false);
      return true;
    };

    tabs.forEach((tab, i) => {
      tab.addEventListener('click', () => goTo(i, false));
      tab.addEventListener('keydown', (event) => {
        if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') {
          return;
        }
        event.preventDefault();
        const step = event.key === 'ArrowRight' ? 1 : -1;
        goTo((i + step + tabs.length) % tabs.length, true);
      });
    });

    root.ncTabs = {
      goTo: (next) => goTo(next, false),
      next: () => goTo((index + 1) % tabs.length, true),
      prev: () => goTo((index - 1 + tabs.length) % tabs.length, true),
      current: () => index,
    };
    emit(root, 'nc-tabs:ready', {}, false);
    return root.ncTabs;
  }

  if (typeof module !== 'undefined') module.exports = { setup };
  if (typeof document !== 'undefined') {
    for (const root of document.querySelectorAll('.nc-tabs')) setup(root);
  }
})();
