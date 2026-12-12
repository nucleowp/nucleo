(function () {
  'use strict';

  // Comportamenti dichiarati (data-nc-behaviors) e script del sito (data-nc-script): ogni nodo si collega una volta sola.
  var SELECTOR = '[data-nc-behaviors], [data-nc-script]';
  var STATE = /^[a-z][a-z0-9-]{0,30}$/;
  var SCRIPT = /^[a-z][a-z0-9-]{0,40}$/;
  var FOCUSABLE = 'a[href], button, input, select, textarea, [tabindex]';
  var bound = new WeakSet();
  var modules = new Map();
  // Dialoghi aperti: l'ultimo è quello in primo piano.
  var openDialogs = [];

  window.nucleo = window.nucleo || {};

  // Comportamenti del nodo; JSON malformato o non array: nessun comportamento, senza errori.
  function parse(el) {
    var raw = el.getAttribute('data-nc-behaviors');
    var list = [];
    if (raw) {
      try { list = JSON.parse(raw); } catch (e) { list = []; }
    }
    return Array.isArray(list) ? list.filter(function (b) { return b && typeof b.type === 'string'; }) : [];
  }

  function behaviorOf(el, type) {
    var list = parse(el);
    for (var i = 0; i < list.length; i++) {
      if (list[i].type === type) return list[i];
    }
    return null;
  }

  // Classe is-<state>; null se lo stato non rispetta la grammatica.
  function classOf(b, fallback) {
    var state = b && typeof b.state === 'string' ? b.state : fallback;
    return typeof state === 'string' && STATE.test(state) ? 'is-' + state : null;
  }

  // aria-expanded o aria-pressed sul nodo, solo se l'attributo è già nel tag.
  function setAria(el, aria, on) {
    if (!el) return;
    var name = aria === 'expanded' ? 'aria-expanded' : aria === 'pressed' ? 'aria-pressed' : null;
    if (name && el.hasAttribute(name)) el.setAttribute(name, on ? 'true' : 'false');
  }

  // Bersaglio del toggle: se stesso, un anchor (id) o l'antenato più vicino (selettore).
  function resolveTarget(el, spec) {
    if (!spec) return el;
    try {
      if (typeof spec.id === 'string') return document.getElementById(spec.id);
      if (typeof spec.closest === 'string' && el.parentElement) return el.parentElement.closest(spec.closest);
    } catch (e) {
      return null;
    }
    return null;
  }

  function isEscape(ev) {
    return ev.key === 'Escape' || ev.key === 'Esc';
  }

  function isDialog(el) {
    return !!el && behaviorOf(el, 'dialog') !== null;
  }

  function recordOf(dialog) {
    for (var i = 0; i < openDialogs.length; i++) {
      if (openDialogs[i].node === dialog) return openDialogs[i];
    }
    return null;
  }

  // Toggle: il bersaglio è un dialogo, oppure riceve o perde la classe is-<state>.
  function bindToggle(el, b) {
    var cls = classOf(b, 'open');
    if (!cls) return;
    var aria = b.aria;

    function isOpenNow(t) {
      return isDialog(t) ? recordOf(t) !== null : t.classList.contains(cls);
    }

    function setOpen(t, on) {
      if (isDialog(t)) {
        if (on) openDialog(t, el, aria);
        else closeDialog(t);
        return;
      }
      if (on) t.classList.add(cls);
      else t.classList.remove(cls);
      setAria(el, aria, on);
    }

    function activate() {
      var t = resolveTarget(el, b.target);
      if (t) setOpen(t, !isOpenNow(t));
    }

    el.addEventListener('click', function (ev) {
      var href = el.getAttribute('href');
      if (typeof href === 'string' && href.charAt(0) === '#') ev.preventDefault();
      activate();
    });

    // Elemento con role="button" aggiunto dal compilatore: Invio e Spazio come un pulsante.
    if (el.getAttribute('role') === 'button') {
      el.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter' || ev.key === ' ' || ev.key === 'Spacebar') {
          ev.preventDefault();
          activate();
        }
      });
    }

    if (b.escape) {
      document.addEventListener('keydown', function (ev) {
        var t = resolveTarget(el, b.target);
        if (!isEscape(ev) || !t || !isOpenNow(t)) return;
        setOpen(t, false);
        el.focus();
      });
    }

    if (b.outside) {
      document.addEventListener('click', function (ev) {
        var t = resolveTarget(el, b.target);
        if (!t || !isOpenNow(t) || el.contains(ev.target) || t.contains(ev.target)) return;
        setOpen(t, false);
      });
    }
  }

  // Rende inerti i fratelli di node dentro parent, quelli che non lo erano già.
  function markInert(parent, keep, record) {
    Array.prototype.forEach.call(parent.children, function (sib) {
      if (sib === keep || sib.hasAttribute('inert')) return;
      sib.setAttribute('inert', '');
      record.inert.push(sib);
    });
  }

  function focusables(dialog) {
    return Array.prototype.filter.call(dialog.querySelectorAll(FOCUSABLE), function (el) {
      return el.getAttribute('tabindex') !== '-1' && !el.hasAttribute('disabled');
    });
  }

  function focusFirst(dialog) {
    var list = focusables(dialog);
    if (list.length) {
      list[0].focus();
      return;
    }
    if (!dialog.hasAttribute('tabindex')) dialog.setAttribute('tabindex', '-1');
    dialog.focus();
  }

  // Tab tiene il fuoco dentro il dialogo in primo piano; Esc lo chiude.
  function onDialogKey(record, ev) {
    if (openDialogs[openDialogs.length - 1] !== record) return;
    if (isEscape(ev)) {
      closeDialog(record.node);
      return;
    }
    if (ev.key !== 'Tab') return;
    var list = focusables(record.node);
    if (!list.length) {
      ev.preventDefault();
      return;
    }
    var first = list[0];
    var last = list[list.length - 1];
    var inside = record.node.contains(document.activeElement);
    if (ev.shiftKey) {
      if (!inside || document.activeElement === first) {
        last.focus();
        ev.preventDefault();
      }
    } else if (!inside || document.activeElement === last) {
      first.focus();
      ev.preventDefault();
    }
  }

  // Clic sullo sfondo (il dialogo stesso) o fuori lo chiudono; il clic sul toggle che l'ha aperto no.
  function onDialogClick(record, ev) {
    if (!record.outside || openDialogs[openDialogs.length - 1] !== record) return;
    var t = ev.target;
    if (record.toggle && record.toggle.contains(t)) return;
    if (t === record.node || !record.node.contains(t)) closeDialog(record.node);
  }

  function openDialog(dialog, toggle, aria) {
    if (recordOf(dialog)) return;
    var entry = behaviorOf(dialog, 'dialog');
    var cls = classOf(entry, 'open');
    if (!cls) return;
    var record = {
      node: dialog,
      cls: cls,
      toggle: toggle,
      aria: aria,
      opener: document.activeElement,
      inert: [],
      outside: entry.outside !== false
    };
    openDialogs.push(record);
    setAria(toggle, aria, true);
    dialog.removeAttribute('hidden');
    dialog.classList.add(cls);
    var node = dialog;
    while (node.parentElement) {
      markInert(node.parentElement, node, record);
      if (node.parentElement === document.body) break;
      node = node.parentElement;
    }
    document.documentElement.classList.add('is-dialog-open');
    record.onKey = function (ev) { onDialogKey(record, ev); };
    record.onClick = function (ev) { onDialogClick(record, ev); };
    document.addEventListener('keydown', record.onKey);
    document.addEventListener('click', record.onClick);
    focusFirst(dialog);
  }

  function closeDialog(dialog) {
    var record = recordOf(dialog);
    if (!record) return;
    openDialogs.splice(openDialogs.indexOf(record), 1);
    document.removeEventListener('keydown', record.onKey);
    document.removeEventListener('click', record.onClick);
    record.inert.forEach(function (el) { el.removeAttribute('inert'); });
    dialog.classList.remove(record.cls);
    dialog.setAttribute('hidden', '');
    if (!openDialogs.length) document.documentElement.classList.remove('is-dialog-open');
    setAria(record.toggle, record.aria, false);
    if (record.opener && record.opener.focus) record.opener.focus();
  }

  // Inview: la classe entra con l'osservatore; senza osservatore o con reduced motion arriva subito.
  function bindInview(el, b) {
    var cls = classOf(b, 'inview');
    if (!cls) return;
    var reduced = typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (typeof window.IntersectionObserver !== 'function' || reduced) {
      el.classList.add(cls);
      return;
    }
    var once = b.once !== false;
    var observer = new window.IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        if (entry.isIntersecting) {
          el.classList.add(cls);
          if (once) observer.disconnect();
        } else if (!once) {
          el.classList.remove(cls);
        }
      });
    }, { threshold: typeof b.threshold === 'number' ? b.threshold : 0.1 });
    observer.observe(el);
  }

  // Scrolled: la pagina oltre offset px; un calcolo per frame, ascolto passivo.
  function bindScrolled(el, b) {
    var cls = classOf(b, 'scrolled');
    if (!cls) return;
    var node = b.root === true ? document.documentElement : el;
    var offset = typeof b.offset === 'number' ? b.offset : 80;
    var queued = false;

    function check() {
      queued = false;
      if ((window.pageYOffset || 0) > offset) node.classList.add(cls);
      else node.classList.remove(cls);
    }

    function schedule() {
      if (queued) return;
      queued = true;
      window.requestAnimationFrame(check);
    }

    window.addEventListener('scroll', schedule, { passive: true });
    check();
  }

  // Import del modulo; window.nucleo.__import lo sostituisce nei test.
  function load(url) {
    var hook = window.nucleo.__import;
    return Promise.resolve().then(function () {
      return typeof hook === 'function' ? hook(url) : import(url);
    });
  }

  function bindScript(el) {
    var name = el.getAttribute('data-nc-script');
    if (typeof name !== 'string' || !SCRIPT.test(name)) return;
    var tag = document.querySelector('script#nucleo-script-' + name + '-js');
    var url = tag ? tag.getAttribute('src') : null;
    if (!url) return;
    var promise = modules.get(url);
    if (!promise) {
      promise = load(url);
      modules.set(url, promise);
    }
    promise.then(function (mod) {
      if (!mod || typeof mod.default !== 'function') return;
      // Secondo argomento: nucleo.api (api.js, caricato prima di questo file quando la pagina ha script del sito).
      return mod.default(el, window.nucleo.api || null);
    }).catch(function (err) {
      console.error('nucleo: site script "' + name + '" failed', err);
    });
  }

  function bindNode(el) {
    if (bound.has(el)) return;
    bound.add(el);
    parse(el).forEach(function (b) {
      if (b.type === 'toggle') bindToggle(el, b);
      else if (b.type === 'inview') bindInview(el, b);
      else if (b.type === 'scrolled') bindScrolled(el, b);
    });
    bindScript(el);
  }

  // Collega radice e discendenti; il DOM aggiunto dopo si collega con una nuova chiamata.
  function init(root) {
    var scope = root || document;
    if (typeof scope.matches === 'function' && scope.matches(SELECTOR)) bindNode(scope);
    Array.prototype.forEach.call(scope.querySelectorAll(SELECTOR), bindNode);
  }

  window.nucleo.behaviors = { init: init };

  if (document.readyState !== 'loading') init(document);
  else document.addEventListener('DOMContentLoaded', function () { init(document); });
})();
