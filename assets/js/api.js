// nucleo.api(el): Promise dell'API del blocco più vicino a el (el stesso o un antenato), o null.
// File classico e idempotente: caricato solo dove serve (ADR-016 §1).
(function () {
  'use strict';
  window.nucleo = window.nucleo || {};
  if (window.nucleo.api) return;

  // Attesa massima del ready di un blocco con script pigro.
  var WAIT = 3000;

  // addEventListener che restituisce la funzione per toglierlo.
  function on(target, type, fn) {
    target.addEventListener(type, fn);
    return function off() {
      target.removeEventListener(type, fn);
    };
  }

  // Primo elemento da el in su con una classe nc-<x> (senza "__"): restituisce radice e nome x.
  function blockOf(el) {
    for (var cur = el; cur; cur = cur.parentElement) {
      var names = String(cur.getAttribute('class') || '').split(/\s+/);
      for (var i = 0; i < names.length; i++) {
        var m = /^nc-([a-z0-9]+(?:-[a-z0-9]+)*)$/.exec(names[i]);
        if (m) return { root: cur, name: m[1] };
      }
    }
    return null;
  }

  // nc-native-form -> ncNativeForm: il nome della proprietà dell'API sulla radice.
  function keyOf(name) {
    return 'nc' + name.split('-').map(function (part) {
      return part.charAt(0).toUpperCase() + part.slice(1);
    }).join('');
  }

  function api(el) {
    var block = blockOf(el);
    if (!block) return Promise.resolve(null);
    var root = block.root;
    var key = keyOf(block.name);
    if (root[key]) return Promise.resolve(root[key]);
    if (!window.nucleo.load) return Promise.resolve(null);
    return new Promise(function (resolve) {
      var off = null;
      var timer = setTimeout(function () {
        off();
        resolve(null);
      }, WAIT);
      off = on(root, 'nc-' + block.name + ':ready', function () {
        clearTimeout(timer);
        off();
        resolve(root[key] || null);
      });
      window.nucleo.load('nc/' + block.name);
    });
  }

  api.on = on;
  window.nucleo.api = api;
})();
