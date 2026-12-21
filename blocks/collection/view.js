// Collezione dinamica nc/collection: filtri via REST, conteggi, paginazione, pannello mobile, vista.
// Senza JavaScript il modulo è un GET normale. Lo script aggiunge is-enhanced e lavora sul markup esistente.
(function () {
	'use strict';

	const SEARCH_DELAY = 300;
	const LIVE_DELAY = 150;
	const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), summary, [tabindex]:not([tabindex="-1"])';
	const TOOL_SELECTOR = '.nc-collection__menu-search, .nc-collection__facet, .nc-collection__index, .nc-collection__chosen, .nc-collection__menu-count, .nc-collection__more-options';

	// Evento del blocco: false se un ascoltatore ha annullato un evento cancellabile.
	function emit(root, name, detail, cancelable) {
		return root.dispatchEvent(new CustomEvent(name, { bubbles: true, cancelable: !!cancelable, detail: detail || {} }));
	}

	// Coppie [nome, valore] di FormData in URLSearchParams, senza valori vuoti.
	function paramsFromEntries(entries) {
		const out = new URLSearchParams();
		for (const [name, value] of entries) {
			if (typeof value === 'string' && value !== '') out.append(name, value);
		}
		return out;
	}

	// Base (con eventuale query) più i parametri; extra sovrascrive.
	function endpointUrl(base, params, extra) {
		const cut = base.indexOf('?');
		const path = cut < 0 ? base : base.slice(0, cut);
		const query = new URLSearchParams(cut < 0 ? '' : base.slice(cut + 1));
		for (const [name, value] of new URLSearchParams(params || '')) query.append(name, value);
		for (const name of Object.keys(extra || {})) query.set(name, extra[name]);
		const qs = query.toString();
		return qs ? path + '?' + qs : path;
	}

	// Da {filtro: {valore: n}} a lista piatta; disabled se non ci sono risultati.
	function applyCounts(counts) {
		const list = [];
		for (const filter of Object.keys(counts || {})) {
			const values = counts[filter] || {};
			for (const value of Object.keys(values)) {
				const n = values[value];
				list.push({ filter, value, n, disabled: optionEmpty(value, n) });
			}
		}
		return list;
	}

	// Conteggio di una singola opzione; un'opzione assente da counts vale 0.
	function countFor(counts, filter, value) {
		const values = counts && Object.prototype.hasOwnProperty.call(counts, filter) ? counts[filter] : null;
		if (!values || !Object.prototype.hasOwnProperty.call(values, value)) return 0;
		const n = values[value];
		return typeof n === 'number' ? n : 0;
	}

	// Opzione senza risultati. La voce che azzera il filtro (valore vuoto) non lo è mai: resta visibile e attiva.
	function optionEmpty(value, n) {
		return value !== '' && n === 0;
	}

	// Il server manda conteggi solo per i filtri che li calcola: senza chiave il filtro non si tocca.
	function hasCountsFor(counts, filter) {
		return !!counts && Object.prototype.hasOwnProperty.call(counts, filter);
	}

	// Path e query di currentHref senza i parametri "<prefix>_" e senza i nomi in names, più params; l'hash resta.
	function mergeUrl(currentHref, prefix, params, names) {
		const current = new URL(currentHref, 'http://localhost');
		const own = prefix + '_';
		const drop = names || [];
		const out = new URLSearchParams();
		for (const [name, value] of current.searchParams) {
			if (!name.startsWith(own) && !drop.includes(name)) out.append(name, value);
		}
		for (const [name, value] of new URLSearchParams(params || '')) out.append(name, value);
		const qs = out.toString();
		return current.pathname + (qs ? '?' + qs : '') + current.hash;
	}

	// Parametri di una query che appartengono alla collezione: prefisso o urlParam condivisi. I valori vuoti non contano.
	function ownParamsOf(search, prefix, names) {
		const own = prefix + '_';
		const out = new URLSearchParams();
		for (const [name, value] of new URLSearchParams(search || '')) {
			if (value !== '' && (name.startsWith(own) || (names || []).includes(name))) out.append(name, value);
		}
		return out;
	}

	// Indirizzo senza i parametri in names, con e senza []; quelli delle collezioni in pagina (prefixes) li scrive ognuna.
	function withoutParams(href, names, prefixes) {
		const url = new URL(href, 'http://localhost');
		const drop = names.filter((name) => !prefixes.some((prefix) => name.startsWith(prefix + '_')));
		for (const key of Array.from(url.searchParams.keys())) {
			if (drop.includes(key.replace(/\[\d*\]$/, ''))) url.searchParams.delete(key);
		}
		return url.href;
	}

	// Stessi parametri in qualunque ordine, senza contare quelli vuoti.
	function sameParams(a, b) {
		const flat = (query) => JSON.stringify(Array.from(new URLSearchParams(query || '')).filter((pair) => pair[1] !== '').map((pair) => pair.join('=')).sort());
		return flat(a) === flat(b);
	}

	// Porta un campo del modulo al valore dei parametri; assente = nessuna scelta. Il nome vale con e senza [].
	function restoreField(field, params) {
		const bare = field.name.replace(/\[\]$/, '');
		const values = [...params.getAll(bare), ...params.getAll(bare + '[]')];
		if (field.type === 'radio') field.checked = values.length ? values.includes(field.value) : field.value === '';
		else if (field.type === 'checkbox') field.checked = values.includes(field.value);
		else if (field.tagName === 'SELECT') {
			field.selectedIndex = 0;
			if (values.length) field.value = values[0];
		} else if (['text', 'number', 'date', 'search'].includes(field.type)) field.value = values[0] || '';
	}

	// Un invio di nc/search comanda più collezioni: aggiunge una sola voce alla cronologia, le altre la aggiornano.
	const pushedEvents = new WeakSet();
	function writeHistory(url, event) {
		if (event && !pushedEvents.has(event) && !sameParams(location.search, new URL(url, location.href).search)) {
			pushedEvents.add(event);
			history.pushState(null, '', url);
		} else {
			history.replaceState(null, '', url);
		}
	}

	// Archivio di termine: null se il filtro archivio è l'unico valore (o manca), altrimenti l'URL dell'archivio con i parametri.
	function archiveTarget(archive, params) {
		if (!archive) return null;
		const values = params.getAll(archive.name);
		if (values.length === 1 && values[0] === archive.value) return null;
		return endpointUrl(archive.url, params);
	}

	// Copia dei parametri senza la coppia del filtro archivio.
	function withoutArchive(params, archive) {
		const out = new URLSearchParams();
		for (const [name, value] of params) {
			if (archive && name === archive.name && value === archive.value) continue;
			out.append(name, value);
		}
		return out;
	}

	// Forma compilata di un messaggio (docs/contracts/messages.md): JSON di segmenti, da un testo che inizia con "[".
	// Restituisce la lista, o null se il testo è di un altro tipo o il JSON non è valido.
	function compiledSegments(text) {
		if (typeof text !== 'string' || text.charAt(0) !== '[') return null;
		try {
			return JSON.parse(text);
		} catch (err) {
			return null;
		}
	}

	// Testo di un argomento letterale; assente = ''.
	function literalArg(value) {
		return value === undefined || value === null ? '' : String(value);
	}

	// Numero del soggetto: numero o stringa numerica (come is_numeric); altrimenti null.
	function numberOf(value) {
		if (typeof value === 'number') return Number.isFinite(value) ? value : null;
		if (typeof value === 'string' && /^\s*[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?\s*$/.test(value)) return Number(value);
		return null;
	}

	// Un filtro di un messaggio, come Builtins. Soggetto vuoto: il risultato è vuoto, tranne che per default.
	function messageFilter(name, subject, args) {
		if (name === 'default') {
			const blank = subject === null || subject === undefined || /^\s*$/.test(String(subject));
			return blank ? literalArg(args[0]) : String(subject);
		}
		if (subject === null || subject === undefined || subject === '') return '';
		if (name === 'plural') {
			const n = numberOf(subject);
			if (n === null) return '';
			let form = args[1];
			if (n === 0) form = args[2] === undefined || args[2] === null ? args[1] : args[2];
			else if (Math.abs(n) === 1) form = args[0];
			return literalArg(form).split('{value}').join(String(n));
		}
		const text = String(subject);
		switch (name) {
			case 'upper': return text.toUpperCase();
			case 'lower': return text.toLowerCase();
			case 'capitalize': {
				const chars = Array.from(text);
				return chars.length ? chars[0].toUpperCase() + chars.slice(1).join('') : '';
			}
			case 'truncate': {
				const n = parseInt(literalArg(args[0]), 10) || 0;
				const chars = Array.from(text);
				if (chars.length <= n) return text;
				return chars.slice(0, n - 1).join('').replace(/\s+$/, '') + '…';
			}
			case 'template': return literalArg(args[0]).split('{value}').join(text);
			default: return text;
		}
	}

	// Testo di un messaggio dalla forma compilata: segmenti stringa o {v, f} (f: [filtro, ...argomenti]).
	// Valore assente = ''. I segmenti {x}, solo lato server, non danno testo.
	function messageText(segments, vars) {
		const map = vars || {};
		let out = '';
		for (const seg of Array.isArray(segments) ? segments : []) {
			if (typeof seg === 'string') {
				out += seg;
				continue;
			}
			if (!seg || typeof seg !== 'object' || typeof seg.v !== 'string') continue;
			let value = Object.prototype.hasOwnProperty.call(map, seg.v) ? map[seg.v] : '';
			if (value === null || value === undefined || typeof value === 'object') value = '';
			for (const f of Array.isArray(seg.f) ? seg.f : []) {
				if (!Array.isArray(f) || typeof f[0] !== 'string') continue;
				value = messageFilter(f[0], value, f.slice(1));
			}
			out += String(value);
		}
		return out;
	}

	function statusText(template, count) {
		const segments = compiledSegments(template);
		if (segments) return messageText(segments, { count });
		return String(template).split('{count}').join(String(count));
	}

	// Sostituisce {nome} con vars.nome; i token senza valore restano come sono. Forma compilata: messageText.
	function fillTemplate(tpl, vars) {
		const segments = compiledSegments(tpl);
		if (segments) return messageText(segments, vars);
		return String(tpl).replace(/\{(\w+)\}/g, (token, name) => (vars && Object.prototype.hasOwnProperty.call(vars, name) ? String(vars[name]) : token));
	}

	// Filtro di un input: il data-filter del contenitore, o il name del campo di ricerca.
	function filterOf(input) {
		const scope = input.closest('[data-filter]');
		if (scope) return scope.getAttribute('data-filter');
		return input.type === 'search' ? input.name : '';
	}

	// Valori scelti nel modulo: opzioni spuntate dei filtri (il valore vuoto "tutti" no) e testo della ricerca.
	// fields: campi del modulo e dei pezzi fuori (ADR-017 6); senza pezzi, solo quelli del modulo.
	function chosenValues(form, fields) {
		const out = [];
		for (const input of fields ? fields('input') : form.querySelectorAll('input')) {
			if (input.type === 'search') {
				const value = String(input.value || '').trim();
				if (value !== '') out.push({ filter: filterOf(input), value, label: value });
				continue;
			}
			if (!input.checked || input.value === '' || !input.closest('[data-filter]')) continue;
			const option = input.closest('[data-option]');
			const label = option ? option.getAttribute('data-label') : null;
			out.push({ filter: filterOf(input), value: input.value, label: label || input.value });
		}
		return out;
	}

	function storageKey(doc, node) {
		return 'nc-view-' + doc + '-' + node;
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

	// Il target di un form esterno è il name di un input di ricerca della collezione.
	function matchesTarget(target, names) {
		return (names || []).includes(target);
	}

	// I name degli input di ricerca serviti da almeno un target di form esterno.
	function targetedNames(targets, names) {
		return (names || []).filter((name) => matchesTarget(name, targets));
	}

	// Numero di input spuntati dentro un menu a tendina.
	function badgeCount(details) {
		return Array.from(details.querySelectorAll('input')).filter((input) => input.checked).length;
	}

	// Testo in minuscolo e senza accenti, per la ricerca nei menu.
	function foldText(s) {
		return (s === null || s === undefined ? '' : String(s)).toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
	}

	// Ogni parola della query è presente nel testo (senza maiuscole e accenti). Query vuota: vero.
	function matchesQuery(text, query) {
		const hay = foldText(text);
		return foldText(query).split(/\s+/).filter(Boolean).every((word) => hay.includes(word));
	}

	// Lettera dell'indice: prima lettera del testo senza accenti in maiuscolo; '#' se non è A–Z.
	function optionLetter(label) {
		const first = foldText(label).charAt(0).toUpperCase();
		return /^[A-Z]$/.test(first) ? first : '#';
	}

	// Opzione visibile se corrisponde alla ricerca, al facet e alla lettera. Stato vuoto: sempre vera.
	function optionVisible(option, state) {
		const query = state && state.query ? state.query : '';
		const facet = state && state.facet ? state.facet : '';
		const letter = state && state.letter ? state.letter : '';
		if (!matchesQuery(option.label, query)) return false;
		if (facet !== '' && option.meta !== facet) return false;
		return letter === '' || option.letter === letter;
	}

	// Stato degli strumenti di un contenitore (menu o fieldset), per elemento.
	const toolStates = new WeakMap();
	function stateOf(scope) {
		let state = toolStates.get(scope);
		if (!state) {
			state = { query: '', facet: '', letter: '' };
			toolStates.set(scope, state);
		}
		return state;
	}

	// Contenitore degli strumenti e delle opzioni: il menu a tendina, o il fieldset degli altri ui.
	function toolScope(el) {
		return el.closest('.nc-collection__menu') || el.closest('[data-filter]') || el.parentElement;
	}

	// Wrapper con data-empty="hide" in cui tutte le opzioni con valore sono nascoste.
	function filterEmpty(wrapper) {
		if (wrapper.getAttribute('data-empty') !== 'hide') return false;
		return Array.from(wrapper.querySelectorAll('[data-option]'))
			.filter((label) => (label.getAttribute('data-option') || '') !== '')
			.every((label) => label.hidden);
	}

	// Marcatori <!--nc:live D-N-->...<!--/nc:live-->, dati dei commenti in ordine. Restituisce le coppie
	// {id, start, end} (indici nell'elenco) in ordine di apertura. La chiusura con id si accoppia all'apertura con lo stesso id;
	// senza id si accoppia all'ultima aperta (annidamento).
	function pairLive(datas) {
		const open = [];
		const pairs = [];
		datas.forEach((data, i) => {
			const text = String(data).trim();
			const start = /^nc:live\s+(\S+)$/.exec(text);
			if (start) {
				open.push({ id: start[1], start: i });
				return;
			}
			const end = /^\/nc:live(?:\s+(\S+))?$/.exec(text);
			if (!end) return;
			let k = open.length - 1;
			if (end[1]) {
				while (k >= 0 && open[k].id !== end[1]) k--;
			}
			if (k < 0) return;
			const top = open[k];
			open.length = k;
			pairs.push({ id: top.id, start: top.start, end: i });
		});
		return pairs.sort((a, b) => a.start - b.start);
	}

	// Nodi fra due nodi fratelli (esclusi).
	function nodesBetween(from, to) {
		const out = [];
		for (let n = from.nextSibling; n && n !== to; n = n.nextSibling) out.push(n);
		return out;
	}

	// Nodi con ascoltatori di questo script: collezione, suoi pezzi fuori dalla radice, modulo nc/search che la comanda.
	const LIVE_KEEP = '.nc-collection, [data-nc-for], form[data-nc-target]';
	const LIVE_OFF = 'data-nc-live-off';

	function keepsNodes(n) {
		return n.nodeType === 1 && !!n.matches && (n.matches(LIVE_KEEP) || !!n.querySelector(LIVE_KEEP));
	}

	// Nasconde o mostra i nodi di una zona che non si sostituisce.
	function toggleKept(nodes, visible) {
		for (const n of nodes) {
			if (n.nodeType !== 1) continue;
			if (!visible) {
				n.setAttribute(LIVE_OFF, '');
				n.style.setProperty('display', 'none', 'important');
			} else if (n.hasAttribute(LIVE_OFF)) {
				n.removeAttribute(LIVE_OFF);
				n.style.removeProperty('display');
			}
		}
	}

	// Sostituisce nel documento i nodi fra i marcatori con quelli dello stesso id nella risposta. Restituisce i nodi inseriti.
	// Salta le coppie il cui contenuto contiene il fuoco e quelle già rimosse da una sostituzione esterna.
	// Una coppia che contiene una collezione non si sostituisce, perché perderebbe gli ascoltatori (#363): si nasconde se
	// nella risposta è vuota, altrimenti si mostra. Le coppie al suo interno si aggiornano per conto loro.
	function swapLive(current, fresh, active, importNode) {
		const pairs = pairLive(current.map((c) => c.data));
		const sources = pairLive(fresh.map((c) => c.data));
		const byId = new Map();
		for (const p of sources) {
			if (!byId.has(p.id)) byId.set(p.id, p);
		}
		const added = [];
		for (const p of pairs) {
			const open = current[p.start];
			const close = current[p.end];
			if (!open.parentNode || open.parentNode !== close.parentNode) continue;
			const src = byId.get(p.id);
			if (!src) continue;
			const fOpen = fresh[src.start];
			const fClose = fresh[src.end];
			if (fOpen.parentNode !== fClose.parentNode) continue;
			const old = nodesBetween(open, close);
			if (active && old.some((n) => n.nodeType === 1 && n.contains(active))) continue;
			const incoming = nodesBetween(fOpen, fClose);
			if (old.some(keepsNodes)) {
				toggleKept(old, incoming.some((n) => n.nodeType === 1));
				continue;
			}
			const next = incoming.map((n) => importNode(n));
			for (const n of old) n.parentNode.removeChild(n);
			for (const n of next) open.parentNode.insertBefore(n, close);
			added.push(...next);
		}
		return added;
	}

	function liveComments(doc) {
		const out = [];
		const walker = doc.createTreeWalker(doc, NodeFilter.SHOW_COMMENT);
		for (let n = walker.nextNode(); n; n = walker.nextNode()) out.push(n);
		return out;
	}

	// Ricarica la pagina e aggiorna i soli marcatori live. Senza marcatori non fa richieste.
	async function refreshLive() {
		const current = liveComments(document);
		if (!pairLive(current.map((c) => c.data)).length) return;
		let html;
		try {
			const res = await fetch(location.href, { credentials: 'same-origin' });
			if (!res.ok) return;
			html = await res.text();
		} catch (err) {
			return;
		}
		const fresh = new DOMParser().parseFromString(html, 'text/html');
		const added = swapLive(current, liveComments(fresh), document.activeElement, (n) => document.importNode(n, true));
		// Una collezione comparsa ora non è ancora avviata.
		for (const n of added) {
			if (n.nodeType !== 1 || !n.isConnected) continue;
			if (n.matches('.nc-collection')) setup(n);
			for (const root of n.querySelectorAll('.nc-collection')) setup(root);
		}
	}

	// Debounce unico: filtri, pager e reset chiamano la stessa funzione.
	let liveTimer = null;
	function scheduleLive() {
		clearTimeout(liveTimer);
		liveTimer = setTimeout(refreshLive, LIVE_DELAY);
	}

	// Stato di caricamento (kind: 'results', 'more' o null): aria-busy sulla radice e sui risultati, data-loading con il
	// tipo sulla radice, link "Carica altri" disattivati (aria-disabled) e, se la richiesta è loro, con la classe is-loading.
	function setLoading(root, results, moreLinks, kind) {
		for (const el of [root, results]) {
			if (kind) el.setAttribute('aria-busy', 'true');
			else el.removeAttribute('aria-busy');
		}
		if (kind) root.setAttribute('data-loading', kind);
		else root.removeAttribute('data-loading');
		for (const link of moreLinks) {
			if (kind) link.setAttribute('aria-disabled', 'true');
			else link.removeAttribute('aria-disabled');
			link.classList.toggle('is-loading', kind === 'more');
		}
	}

	const api = { paramsFromEntries, endpointUrl, applyCounts, countFor, optionEmpty, hasCountsFor, mergeUrl, ownParamsOf, withoutParams, sameParams, restoreField, writeHistory, archiveTarget, withoutArchive, statusText, fillTemplate, messageText, chosenValues, storageKey, topLayer, matchesTarget, targetedNames, pairLive, swapLive, badgeCount, foldText, matchesQuery, filterEmpty, optionVisible, optionLetter, setLoading };

	function setup(root) {
		const endpoint = root.getAttribute('data-endpoint');
		const prefix = root.getAttribute('data-prefix') || 'f';
		const doc = root.getAttribute('data-doc');
		const node = root.getAttribute('data-nc-collection');
		const ownParams = (root.getAttribute('data-params') || '').split(' ').filter(Boolean);
		// Archivio di termine: nome, valore e URL insieme, altrimenti niente.
		const archiveName = root.getAttribute('data-archive-name');
		const archiveValue = root.getAttribute('data-archive-value');
		const archiveUrl = root.getAttribute('data-archive-url');
		const archive = archiveName && archiveValue && archiveUrl ? { name: archiveName, value: archiveValue, url: archiveUrl } : null;
		// Pezzi fuori dalla radice: [data-nc-for="<nodo>"] nel documento (ADR-017 6). Quelli dentro la radice li trova la radice.
		const parts = node ? Array.from(document.querySelectorAll('[data-nc-for]')).filter((el) => el.getAttribute('data-nc-for') === node && !root.contains(el)) : [];
		// Ricerca nella radice e nei pezzi fuori.
		const within = (selector) => {
			const list = Array.from(root.querySelectorAll(selector));
			for (const part of parts) list.push(...part.querySelectorAll(selector));
			return list;
		};
		const one = (selector) => within(selector)[0] || null;
		const inScope = (el) => root.contains(el) || parts.some((part) => part.contains(el));
		const form = one('.nc-collection__form');
		const results = one('.nc-collection__results');
		const countEl = one('.nc-collection-count');
		const statusEl = one('.nc-collection__status');
		const openBtn = one('.nc-collection__open');
		const panel = one('.nc-collection__panel');
		const views = one('.nc-collection__views');
		const chipsEl = one('[data-active]');
		if (!endpoint || !form || !results) return;
		// Campi dei pezzi fuori: il modulo li riceve con l'attributo form, assegnato qui (ADR-017 6).
		const fields = (selector) => [...form.querySelectorAll(selector), ...parts.flatMap((part) => Array.from(part.querySelectorAll(selector)))];
		if (parts.length) {
			if (!form.id) form.id = 'nc-' + node + '-form';
			for (const part of parts) {
				for (const field of part.querySelectorAll('input, select, button')) field.setAttribute('form', form.id);
			}
		}
		// Clic, tasti, cambi e input della radice e dei pezzi fuori.
		const listen = (type, handler) => {
			root.addEventListener(type, handler);
			for (const part of parts) part.addEventListener(type, handler);
		};

		root.classList.add('is-enhanced');
		let seq = 0;
		let previewSeq = 0;
		let timer = null;
		// Parametri dei risultati mostrati o richiesti: a Indietro e Avanti dice se c'è qualcosa da ripristinare.
		let shown = String(ownParamsOf(location.search, prefix, ownParams));
		// Modalità differita: i cambi aggiornano solo l'anteprima, i risultati si aggiornano con Applica.
		const deferred = root.getAttribute('data-apply') === 'deferred';
		const mobile = window.matchMedia ? window.matchMedia('(max-width: 767px)') : null;
		// Contenitori con strumenti per le opzioni (ricerca, facet, indice, scelte, conteggio, altre).
		const toolScopes = new Set(within(TOOL_SELECTOR).map((el) => toolScope(el)));

		const hit = (target, selector) => {
			const el = target && target.closest ? target.closest(selector) : null;
			return el && inScope(el) ? el : null;
		};
		const isDrawerOpen = () => !!panel && panel.classList.contains('is-open');
		const currentParams = () => paramsFromEntries(new FormData(form));
		// Se l'archivio di termine cambia la pagina, va all'archivio e non richiede nulla qui.
		const toArchive = (params) => {
			const url = archiveTarget(archive, params);
			if (url === null) return false;
			location.assign(url);
			return true;
		};
		const loading = (kind) => setLoading(root, results, within('.nc-collection__more'), kind);
		const load = async (url) => {
			const headers = { Accept: 'application/json' };
			if (root.dataset.restNonce) headers['X-WP-Nonce'] = root.dataset.restNonce;
			const res = await fetch(url, { headers });
			const data = await res.json();
			if (!res.ok || !data || data.ok !== true || typeof data.html !== 'string') {
				throw new Error('invalid response');
			}
			return data;
		};

		// Conteggi accanto alle opzioni, testo di stato, contatore, testi con {count}, chip.
		// preview: anteprima della modalità differita. I filtri con data-empty="hide" restano visibili (si nascondono
		// solo le opzioni a zero): il filtro intero sparisce o ricompare solo quando cambiano i risultati.
		function applyResponse(data, preview) {
			if (typeof data.status === 'string') {
				if (countEl) countEl.textContent = data.status;
				if (statusEl) statusEl.textContent = data.status;
			}
			// Totale dei risultati: l'endpoint lo chiama count (found resta per i componenti che lo passano).
			const found = typeof data.count === 'number' ? data.count : data.found;
			if (typeof found === 'number') {
				// L'anteprima non cambia l'elenco: data-found resta il totale dei risultati mostrati.
				if (!preview) root.setAttribute('data-found', String(found));
				for (const el of within('[data-hide-zero]')) el.hidden = found === 0;
				// Solo i testi con {count} dei risultati: +N e il conteggio del menu hanno i loro valori.
				for (const el of within('[data-template]:not(.nc-collection__more-options):not(.nc-collection__menu-count)')) {
					el.textContent = api.fillTemplate(el.getAttribute('data-template'), { count: found });
				}
			}
			for (const fieldset of within('[data-filter]')) {
				const filter = fieldset.getAttribute('data-filter');
				if (!api.hasCountsFor(data.counts, filter)) continue;
				// data-count sul wrapper: paren (predefinito), plain, none. data-empty="hide" nasconde le opzioni a zero.
				const mode = fieldset.getAttribute('data-count') || 'paren';
				const hideEmpty = fieldset.getAttribute('data-empty') === 'hide';
				for (const label of fieldset.querySelectorAll('[data-option]')) {
					const value = label.getAttribute('data-option') || '';
					const n = api.countFor(data.counts, filter, value);
					const none = api.optionEmpty(value, n);
					const input = label.querySelector('input');
					if (input) input.disabled = none && !input.checked;
					label.hidden = hideEmpty && none;
					const span = label.querySelector('[data-count]');
					if (span) span.textContent = mode === 'plain' ? String(n) : mode === 'none' ? '' : '(' + n + ')';
				}
			}
			refreshBadges();
			refreshAllTools();
			if (data.counts && !preview) refreshEmptyFilters();
			rebuildChips();
		}

		// Aggiunge gli <li> e i gruppi (section) della risposta e sostituisce il pager. Restituisce i nodi nuovi da mettere a fuoco.
		function appendItems(html) {
			const items = one('.nc-collection__items');
			const groups = one('.nc-collection__groups');
			const wrap = document.createElement('div');
			wrap.innerHTML = html;
			const added = Array.from(wrap.children).filter((el) => el.tagName === 'LI');
			if (items) for (const li of added) items.appendChild(li);
			const sections = Array.from(wrap.querySelectorAll('.nc-collection__group'));
			if (groups) for (const section of sections) groups.appendChild(section);
			const oldPager = one('.nc-collection__pager');
			const newPager = wrap.querySelector('.nc-collection__pager');
			if (oldPager && newPager) oldPager.replaceWith(newPager);
			else if (oldPager) oldPager.remove();
			else if (newPager) results.appendChild(newPager);
			return sections.length ? sections : added;
		}

		function focusFirst(added) {
			const first = added[0];
			if (!first) return;
			const target = first.querySelector(FOCUSABLE);
			if (target) {
				target.focus();
			} else {
				first.tabIndex = -1;
				first.focus();
			}
		}

		// Imposta il controllo del filtro (select, radio o checkbox) sul valore indicato.
		function setFilterValue(filter, value) {
			const fieldset = fields('[data-filter]').find((el) => el.getAttribute('data-filter') === filter);
			if (!fieldset) return;
			const select = fieldset.tagName === 'SELECT' ? fieldset : fieldset.querySelector('select');
			if (select) {
				select.value = value;
				return;
			}
			for (const input of fieldset.querySelectorAll('input[type="radio"], input[type="checkbox"]')) {
				input.checked = input.value === value;
			}
		}

		// Imposta i valori di un filtro (array per opzioni, testo per la ricerca) senza inviare nulla.
		function setValues(key, values) {
			const list = Array.isArray(values) ? values.map(String) : null;
			for (const input of fields('input')) {
				if (!key || filterOf(input) !== key) continue;
				if (input.type === 'search') {
					input.value = list ? list.join(' ') : String(values);
				} else if (list !== null && input.type === 'radio') {
					input.checked = list.includes(input.value) || (list.length === 0 && input.value === '');
				} else if (list !== null && input.type === 'checkbox') {
					input.checked = list.includes(input.value);
				}
			}
			clearTimeout(timer);
			if (deferred) preview();
			else refresh();
		}

		// Chip: toglie dal modulo la scelta del chip (opzione spuntata o testo di ricerca).
		function clearChip(chip) {
			const filter = chip.getAttribute('data-filter');
			const value = chip.getAttribute('data-value');
			for (const input of fields('input')) {
				if (input.type === 'search') {
					if (filterOf(input) === filter) input.value = '';
					continue;
				}
				const scope = input.closest('[data-filter]');
				if (!scope || scope.getAttribute('data-filter') !== filter) continue;
				if (input.type === 'radio') input.checked = input.value === '';
				else if (input.value === value) input.checked = false;
			}
		}

		// Etichetta del pulsante di rimozione di un chip (aria-label), dal contenitore dei chip.
		function removeLabel() {
			return (chipsEl && chipsEl.getAttribute('data-remove-label')) || 'Remove {label}';
		}

		// Pulsante chip di una scelta: stesso markup per la barra dei chip e per la riga delle scelte di un filtro.
		function chipButton(chip) {
			const btn = document.createElement('button');
			btn.type = 'button';
			btn.className = 'nc-collection__chip';
			btn.setAttribute('data-filter', chip.filter);
			btn.setAttribute('data-value', chip.value);
			btn.setAttribute('aria-label', api.fillTemplate(removeLabel(), { label: chip.label }));
			btn.appendChild(document.createTextNode(chip.label));
			const x = document.createElement('span');
			x.className = 'nc-collection__chip-x';
			x.setAttribute('aria-hidden', 'true');
			x.textContent = '×';
			btn.appendChild(x);
			return btn;
		}

		// Chip dei valori scelti, ricostruiti dal modulo; il contenitore si nasconde se non ce ne sono.
		function rebuildChips() {
			if (!chipsEl) return;
			const chips = api.chosenValues(form, fields);
			chipsEl.textContent = '';
			for (const chip of chips) chipsEl.appendChild(chipButton(chip));
			chipsEl.hidden = chips.length === 0;
		}

		// Riga delle scelte di un filtro (data-chosen): i chip delle opzioni spuntate nel contenitore.
		function rebuildChosen(scope, row) {
			const key = row.getAttribute('data-chosen') || '';
			const values = new Set(Array.from(scope.querySelectorAll('[data-option]'), (el) => el.getAttribute('data-option')));
			for (const old of Array.from(row.querySelectorAll('.nc-collection__chip'))) old.remove();
			const chips = api.chosenValues(form, fields).filter((chip) => chip.filter === key && values.has(chip.value));
			for (const chip of chips) row.appendChild(chipButton(chip));
			row.hidden = chips.length === 0;
		}

		// Svuota il modulo a mano: form.reset() riporterebbe i valori del markup iniziale, cioè dell'URL di partenza.
		function clearForm() {
			for (const input of fields('input')) {
				const type = input.type;
				if (type === 'checkbox') input.checked = false;
				else if (type === 'radio') input.checked = input.value === '';
				else if (['text', 'number', 'date', 'search'].includes(type)) input.value = '';
			}
			for (const select of fields('select')) select.selectedIndex = 0;
		}

		// Azzera solo i filtri: ordinamento e termine dell'archivio restano.
		function clearFilters() {
			const keep = new URLSearchParams();
			const sort = currentParams().get(prefix + '_sort');
			if (sort) keep.append(prefix + '_sort', sort);
			if (archive) keep.append(archive.name, archive.value);
			for (const field of fields('input, select')) {
				if (field.name) restoreField(field, keep);
			}
		}

		// Badge dei menu a tendina: numero di opzioni spuntate, nascosto a zero.
		function refreshBadges() {
			for (const badge of within('[data-badge]')) {
				const details = badge.closest('.nc-collection__dropdown');
				if (!details) continue;
				const count = api.badgeCount(details);
				badge.textContent = String(count);
				badge.hidden = count === 0;
			}
		}

		// Strumenti di un contenitore: ricerca, facet e lettera (aria-pressed), opzioni filtrate, limite,
		// conteggio del menu e riga delle scelte. Il testo della ricerca è la fonte dello stato.
		function refreshTools(scope) {
			const state = stateOf(scope);
			const search = scope.querySelector('.nc-collection__menu-search');
			state.query = search ? search.value : '';
			for (const btn of scope.querySelectorAll('.nc-collection__facet [data-facet]')) {
				btn.setAttribute('aria-pressed', String((btn.getAttribute('data-facet') || '') === state.facet));
			}
			for (const btn of scope.querySelectorAll('.nc-collection__index [data-letter]')) {
				btn.setAttribute('aria-pressed', String((btn.getAttribute('data-letter') || '') === state.letter));
			}
			// Chiave del facet: data-facet-key sul gruppo dei facet; la sua opzione è data-meta-KEY.
			const facetGroup = scope.querySelector('.nc-collection__facet');
			const facetKey = facetGroup ? facetGroup.getAttribute('data-facet-key') || '' : '';
			const metaAttr = 'data-meta-' + facetKey.split('_').join('-');
			const active = state.query !== '' || state.facet !== '' || state.letter !== '';
			let shown = 0;
			let total = 0;
			for (const el of scope.querySelectorAll('[data-option]')) {
				const option = {
					label: el.textContent,
					meta: facetKey ? el.getAttribute(metaAttr) || '' : '',
					letter: api.optionLetter(el.getAttribute('data-label') || el.textContent),
				};
				const visible = api.optionVisible(option, state);
				el.classList.toggle('is-filtered-out', !visible);
				if (el.getAttribute('data-option') === '') continue;
				total++;
				if (visible && !el.hidden) shown++;
			}
			applyLimit(scope, active);
			const menuCount = scope.querySelector('.nc-collection__menu-count');
			if (menuCount) {
				menuCount.textContent = api.fillTemplate(menuCount.getAttribute('data-template') || '', { shown, total, selected: api.badgeCount(scope) });
			}
			for (const row of scope.querySelectorAll('.nc-collection__chosen')) rebuildChosen(scope, row);
		}

		// Limite: con ricerca, facet o lettera attivi le opzioni nascoste (is-collapsed) si mostrano; alla fine tornano nascoste.
		function applyLimit(scope, active) {
			if (active) {
				for (const el of scope.querySelectorAll('[data-option].is-collapsed')) {
					el.classList.remove('is-collapsed');
					el.setAttribute('data-limit-hidden', '');
				}
			} else {
				for (const el of scope.querySelectorAll('[data-option][data-limit-hidden]')) {
					el.removeAttribute('data-limit-hidden');
					el.classList.add('is-collapsed');
				}
			}
			const more = scope.querySelector('.nc-collection__more-options');
			if (!more) return;
			const n = scope.querySelectorAll('[data-option].is-collapsed').length;
			more.textContent = api.fillTemplate(more.getAttribute('data-template') || '', { count: n });
			more.hidden = active || n === 0;
		}

		function refreshAllTools() {
			for (const scope of toolScopes) refreshTools(scope);
		}

		// Wrapper con data-empty="hide" nascosti quando non resta nessuna opzione.
		function refreshEmptyFilters() {
			for (const wrapper of within('[data-filter][data-empty="hide"]')) {
				wrapper.hidden = api.filterEmpty(wrapper);
			}
		}

		// Nasconde nel menu le opzioni che non corrispondono alla ricerca (classe is-filtered-out).
		function filterMenu(search) {
			refreshTools(toolScope(search));
		}

		// Reset del menu: deseleziona le opzioni, svuota la ricerca e avvisa il form.
		function resetMenu(details) {
			for (const input of details.querySelectorAll('input')) {
				if (input.type === 'radio') input.checked = input.value === '';
				else if (input.type === 'checkbox') input.checked = false;
			}
			const search = details.querySelector('.nc-collection__menu-search');
			if (search) {
				search.value = '';
				filterMenu(search);
			}
			form.dispatchEvent(new Event('change', { bubbles: true }));
		}

		// Applica il menu: lo chiude e riporta il fuoco sul riepilogo.
		function applyMenu(details) {
			details.open = false;
			const summary = details.querySelector('summary');
			if (summary) summary.focus();
		}

		// Ricarica i risultati con lo stato del modulo. Errore: invio GET senza script.
		// event: invio di nc/search, che aggiunge una voce alla cronologia; gli altri cambi aggiornano quella corrente.
		// dropped: filtri azzerati dall'invio, da togliere dall'indirizzo anche per le collezioni che non sono in pagina.
		async function refresh(event, dropped) {
			const raw = currentParams();
			if (toArchive(raw)) return;
			const params = withoutArchive(raw, archive);
			if (!emit(root, 'nc-collection:beforeupdate', { params }, true)) return;
			const mine = ++seq;
			shown = String(params);
			loading('results');
			let data;
			try {
				data = await load(endpointUrl(endpoint, params));
			} catch (err) {
				form.submit();
				return;
			}
			// Una richiesta più recente tiene lo stato di caricamento e lo toglie quando finisce.
			if (mine !== seq) return;
			results.innerHTML = data.html;
			loading(null);
			applyResponse(data);
			const prefixes = Array.from(document.querySelectorAll('[data-nc-collection]'), (el) => el.getAttribute('data-prefix') || 'f');
			const href = dropped ? withoutParams(location.href, dropped, prefixes) : location.href;
			writeHistory(mergeUrl(href, prefix, params, ownParams), event);
			scheduleLive();
			root.dispatchEvent(new CustomEvent('nc-collection:update', { bubbles: true, detail: { params, data } }));
		}

		// Indietro e Avanti: modulo e risultati tornano allo stato dell'indirizzo, senza scrivere la cronologia.
		// Un cambio del solo hash, o dei parametri di altri, non richiede nulla. Errore: la pagina si ricarica.
		async function restore() {
			const params = ownParamsOf(location.search, prefix, ownParams);
			if (sameParams(shown, params)) return;
			shown = String(params);
			const mine = ++seq;
			clearTimeout(timer);
			const state = new URLSearchParams(params);
			if (archive && !state.has(archive.name)) state.append(archive.name, archive.value);
			for (const field of fields('input, select')) {
				if (field.name) restoreField(field, state);
			}
			// Il modulo nc/search che comanda la collezione mostra lo stesso testo.
			for (const targetForm of document.querySelectorAll('form[data-nc-target]')) {
				const name = targetForm.getAttribute('data-nc-target');
				if (!fields('input[type="search"]').some((el) => el.name === name)) continue;
				for (const input of targetForm.querySelectorAll('input')) {
					const value = params.get(name) || '';
					if (input.name !== name || input.value === value) continue;
					input.value = value;
					input.dispatchEvent(new Event('input', { bubbles: true }));
				}
			}
			loading('results');
			let data;
			try {
				data = await load(endpointUrl(endpoint, params));
			} catch (err) {
				if (mine === seq) location.reload();
				return;
			}
			if (mine !== seq) return;
			results.innerHTML = data.html;
			loading(null);
			applyResponse(data);
			scheduleLive();
			root.dispatchEvent(new CustomEvent('nc-collection:update', { bubbles: true, detail: { params, data } }));
		}

		// Anteprima (modalità differita): conteggi, badge, filtri, testi e chip. Risultati e URL non cambiano.
		async function preview() {
			const raw = currentParams();
			if (toArchive(raw)) return;
			const params = withoutArchive(raw, archive);
			// Contatore proprio: un'anteprima non scarta i risultati di un aggiornamento già partito.
			const mine = ++previewSeq;
			const commit = seq;
			let data;
			try {
				data = await load(endpointUrl(endpoint, params));
			} catch (err) {
				return;
			}
			if (mine !== previewSeq || commit !== seq) return;
			applyResponse(data, true);
			root.dispatchEvent(new CustomEvent('nc-collection:preview', { bubbles: true, detail: { params, data } }));
		}

		// Link del pager: "Carica altri" accoda, il resto sostituisce i risultati.
		async function goToPage(link, more) {
			const url = new URL(link.getAttribute('href'), location.href);
			const page = url.searchParams.get(prefix + '_page');
			const raw = currentParams();
			if (page) raw.set(prefix + '_page', page);
			if (toArchive(raw)) return;
			if (!page) {
				location.assign(url.href);
				return;
			}
			const params = withoutArchive(raw, archive);
			const mine = ++seq;
			if (!more) shown = String(params);
			loading(more ? 'more' : 'results');
			let data;
			try {
				data = await load(endpointUrl(endpoint, params, more ? { append: '1' } : null));
			} catch (err) {
				location.assign(mergeUrl(location.href, prefix, params, ownParams));
				return;
			}
			if (mine !== seq) return;
			if (more) {
				const added = appendItems(data.html);
				loading(null);
				applyResponse(data);
				focusFirst(added);
				return;
			}
			results.innerHTML = data.html;
			loading(null);
			applyResponse(data);
			history.pushState(null, '', mergeUrl(location.href, prefix, params, ownParams));
			results.focus();
			scheduleLive();
		}

		function setView(name) {
			root.setAttribute('data-view', name);
			for (const btn of within('.nc-collection__views [data-view]')) {
				btn.setAttribute('aria-pressed', String(btn.getAttribute('data-view') === name));
			}
			try {
				localStorage.setItem(api.storageKey(doc, node), name);
			} catch (err) {
				// Archiviazione non disponibile: la scelta vale solo per questa visita.
			}
		}

		// Drawer espanso: ogni menu del pannello si apre e resta aperto (data-forced-open); senza la classe non fa nulla.
		function forceDropdowns(open) {
			for (const dd of panel.querySelectorAll('details.nc-collection__dropdown')) {
				if (open) {
					dd.open = true;
					dd.setAttribute('data-forced-open', '');
				} else if (dd.hasAttribute('data-forced-open')) {
					dd.open = false;
					dd.removeAttribute('data-forced-open');
				}
			}
		}

		function openDrawer() {
			if (!panel) return;
			panel.classList.add('is-open');
			topLayer(panel, true);
			panel.setAttribute('role', 'dialog');
			panel.setAttribute('aria-modal', 'true');
			if (openBtn) openBtn.setAttribute('aria-expanded', 'true');
			if (root.classList.contains('nc-collection--drawer-expanded')) forceDropdowns(true);
			const first = panel.querySelector(FOCUSABLE);
			if (first) first.focus();
		}

		function closeDrawer(restoreFocus) {
			if (!panel || !isDrawerOpen()) return;
			forceDropdowns(false);
			panel.classList.remove('is-open');
			topLayer(panel, false);
			panel.removeAttribute('role');
			panel.removeAttribute('aria-modal');
			if (openBtn) {
				openBtn.setAttribute('aria-expanded', 'false');
				if (restoreFocus) openBtn.focus();
			}
		}

		function trapFocus(event) {
			const items = panel.querySelectorAll(FOCUSABLE);
			if (!items.length) return;
			const first = items[0];
			const last = items[items.length - 1];
			const active = document.activeElement;
			const outside = !panel.contains(active);
			if (event.shiftKey && (active === first || outside)) {
				event.preventDefault();
				last.focus();
			} else if (!event.shiftKey && (active === last || outside)) {
				event.preventDefault();
				first.focus();
			}
		}

		const onSubmit = (event) => {
			event.preventDefault();
			clearTimeout(timer);
			// Composta: l'invio da un pezzo dentro un offcanvas aperto della radice chiude quell'offcanvas (ADR-017 5).
			if (root.classList.contains('nc-collection--composed')) {
				const source = event.submitter || document.activeElement;
				const oc = source && source.closest ? source.closest('.nc-offcanvas') : null;
				if (oc && root.contains(oc) && oc.classList.contains('is-open') && oc.ncOffcanvas) oc.ncOffcanvas.close();
			}
			// Con il drawer aperto, l'invio chiude il drawer dopo l'aggiornamento.
			refresh().then(() => {
				if (isDrawerOpen()) closeDrawer(true);
			});
		};
		const onChange = (event) => {
			clearTimeout(timer);
			refreshBadges();
			refreshAllTools();
			// L'ordinamento si applica subito anche in modalità differita: su desktop non c'è un Applica generale.
			const sorting = event && event.target && event.target.closest && event.target.closest('.nc-collection__sort');
			if (deferred && !sorting) preview();
			else refresh();
		};
		const onInput = (event) => {
			if (event.target.type !== 'search') return;
			clearTimeout(timer);
			timer = setTimeout(deferred ? preview : refresh, SEARCH_DELAY);
		};
		form.addEventListener('submit', onSubmit);
		form.addEventListener('change', onChange);
		form.addEventListener('input', onInput);
		// I pezzi fuori dal modulo non sono nel form: il cambio e l'input arrivano a loro.
		for (const part of parts) {
			part.addEventListener('change', onChange);
			part.addEventListener('input', onInput);
		}

		// La ricerca nel menu filtra le opzioni già presenti: non invia il form.
		for (const search of within('.nc-collection__menu-search')) {
			search.addEventListener('input', (event) => {
				event.stopPropagation();
				filterMenu(search);
			});
		}

		const onClick = (event) => {
			// Con il menu forzato aperto (drawer espanso) il riepilogo non chiude il menu.
			if (hit(event.target, 'details[data-forced-open] > summary')) {
				event.preventDefault();
				return;
			}
			if (hit(event.target, '.nc-collection-reset')) {
				event.preventDefault();
				clearTimeout(timer);
				clearForm();
				refresh();
				return;
			}
			const chip = hit(event.target, '.nc-collection__chip');
			if (chip) {
				clearTimeout(timer);
				clearChip(chip);
				refresh();
				return;
			}
			const pagerLink = hit(event.target, '.nc-collection__pager a');
			if (pagerLink) {
				event.preventDefault();
				// Link disattivato durante una richiesta: niente doppi clic.
				if (pagerLink.getAttribute('aria-disabled') === 'true') return;
				goToPage(pagerLink, pagerLink.classList.contains('nc-collection__more'));
				return;
			}
			const groupMore = hit(event.target, '.nc-collection__group-more a');
			if (groupMore) {
				event.preventDefault();
				clearTimeout(timer);
				// «Tutti» del gruppo: il filtro passa al valore del gruppo, poi si aggiornano i risultati.
				setFilterValue(groupMore.getAttribute('data-filter'), groupMore.getAttribute('data-value'));
				refresh();
				return;
			}
			const facetBtn = hit(event.target, '.nc-collection__facet [data-facet]');
			if (facetBtn) {
				const scope = toolScope(facetBtn);
				stateOf(scope).facet = facetBtn.getAttribute('data-facet') || '';
				refreshTools(scope);
				return;
			}
			const letterBtn = hit(event.target, '.nc-collection__index [data-letter]');
			if (letterBtn) {
				const scope = toolScope(letterBtn);
				const state = stateOf(scope);
				const letter = letterBtn.getAttribute('data-letter') || '';
				// La stessa lettera di nuovo toglie il filtro.
				state.letter = state.letter === letter ? '' : letter;
				refreshTools(scope);
				return;
			}
			const more = hit(event.target, '.nc-collection__more-options');
			if (more) {
				const scope = toolScope(more);
				for (const el of scope.querySelectorAll('[data-option].is-collapsed')) el.classList.remove('is-collapsed');
				more.hidden = true;
				return;
			}
			const menuReset = hit(event.target, '.nc-collection__menu-reset');
			if (menuReset) {
				const details = menuReset.closest('details');
				if (details) resetMenu(details);
				return;
			}
			const menuApply = hit(event.target, '.nc-collection__menu-apply');
			if (menuApply) {
				const details = menuApply.closest('details');
				if (details) applyMenu(details);
				if (deferred) {
					clearTimeout(timer);
					refresh();
				}
				return;
			}
			const view = hit(event.target, '.nc-collection__views [data-view]');
			if (view) {
				setView(view.getAttribute('data-view'));
				return;
			}
			if (hit(event.target, '.nc-collection__open')) {
				if (isDrawerOpen()) closeDrawer(true);
				else openDrawer();
				return;
			}
			if (hit(event.target, '.nc-collection__close')) closeDrawer(true);
		};
		const onKeydown = (event) => {
			if (event.key === 'Tab' && isDrawerOpen()) {
				trapFocus(event);
				return;
			}
			if (event.key !== 'Escape') return;
			const dropdown = one('details.nc-collection__dropdown[open]:not([data-forced-open])');
			if (dropdown) {
				dropdown.open = false;
				const summary = dropdown.querySelector('summary');
				if (summary) summary.focus();
				return;
			}
			if (isDrawerOpen()) closeDrawer(true);
		};
		listen('click', onClick);
		listen('keydown', onKeydown);
		window.addEventListener('popstate', restore);

		// Form nc/search della pagina con data-nc-target: l'invio copia il valore nel campo della collezione.
		const searchInputs = within('input[type="search"]');
		const searchNames = searchInputs.map((input) => input.name);
		// Il campo di ricerca che il form esterno pilota non si mostra nella collezione.
		const externalTargets = Array.from(document.querySelectorAll('form[data-nc-target]'), (el) => el.getAttribute('data-nc-target'));
		const hiddenNames = api.targetedNames(externalTargets, searchNames);
		for (const input of searchInputs) {
			const filter = input.closest('.nc-collection__filter');
			if (filter && hiddenNames.includes(input.name)) filter.hidden = true;
		}
		for (const targetForm of document.querySelectorAll('form[data-nc-target]')) {
			const target = targetForm.getAttribute('data-nc-target');
			if (!api.matchesTarget(target, searchNames)) continue;
			// Con navigate l'invio ricarica la pagina: lo gestisce solo nc/search, altrimenti la cronologia ha una voce doppia (#370).
			if (targetForm.hasAttribute('data-navigate')) continue;
			targetForm.addEventListener('submit', (event) => {
				event.preventDefault();
				const field = Array.from(targetForm.querySelectorAll('input')).find((el) => el.name === target);
				const input = searchInputs.find((el) => el.name === target);
				if (!input) return;
				const text = field ? field.value : '';
				// resetFilters: un testo diverso azzera i filtri; restano l'ordinamento e il termine dell'archivio.
				let dropped = null;
				if (targetForm.hasAttribute('data-reset-filters') && text.trim() !== input.value.trim()) {
					dropped = targetForm.getAttribute('data-reset-filters').split(' ').filter(Boolean);
					clearFilters();
				}
				input.value = text;
				clearTimeout(timer);
				refresh(event, dropped);
			});
		}

		// Chiudi nasce con hidden (senza script non serve): con lo script lo mostra il CSS del drawer aperto.
		for (const close of within('.nc-collection__close')) close.hidden = false;

		if (openBtn) {
			const sync = () => {
				openBtn.hidden = mobile ? !mobile.matches : false;
				if (mobile && !mobile.matches && isDrawerOpen()) closeDrawer(false);
			};
			if (mobile && mobile.addEventListener) mobile.addEventListener('change', sync);
			sync();
		}

		if (views) {
			views.hidden = false;
			let saved = null;
			try {
				saved = localStorage.getItem(api.storageKey(doc, node));
			} catch (err) {
				saved = null;
			}
			const known = Array.from(views.querySelectorAll('[data-view]')).some((b) => b.getAttribute('data-view') === saved);
			if (saved && known) setView(saved);
		}

		// Interfaccia per altri script: valori dei filtri, anteprima, applicazione.
		root.ncCollection = {
			params: currentParams,
			set: setValues,
			apply: () => refresh(),
			preview: () => preview(),
		};
		emit(root, 'nc-collection:ready', {}, false);

		refreshBadges();
		refreshAllTools();
	}

	// Chiude i menu a tendina aperti quando si clicca fuori; quelli forzati nel drawer espanso restano aperti.
	function closeDropdowns(event) {
		for (const dd of document.querySelectorAll('.nc-collection details.nc-collection__dropdown[open]')) {
			if (!dd.contains(event.target) && !dd.hasAttribute('data-forced-open')) dd.open = false;
		}
	}

	function init() {
		for (const root of document.querySelectorAll('.nc-collection')) setup(root);
		document.addEventListener('click', closeDropdowns);
	}

	if (typeof module !== 'undefined') module.exports = api;
	if (typeof document !== 'undefined') {
		if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
		else init();
	}
})();
