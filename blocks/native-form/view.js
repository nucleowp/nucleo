// Modulo nativo nc/native-form: passaggi, validazione, invio REST e codice OTP.
// Senza JavaScript il modulo è un POST normale con redirect. Lo script aggiunge is-enhanced e lavora sul markup esistente.
(function () {
	'use strict';

	const FALLBACK_ERROR = 'Sending failed. Try again.';
	const FALLBACK_INVALID = 'Check this field.';
	const CONTROL = 'input:not([type="hidden"]), select, textarea';
	const CAPTCHA_ACTION = 'nucleo_form';

	const hasOwn = (obj, key) => Object.prototype.hasOwnProperty.call(obj, key);

	// Evento del blocco: false se un ascoltatore ha annullato un evento cancellabile.
	function emit(root, name, detail, cancelable) {
		return root.dispatchEvent(new CustomEvent(name, { bubbles: true, cancelable: !!cancelable, detail: detail || {} }));
	}

	// Pulsanti di navigazione per il passaggio corrente (current parte da 0).
	function visibleSteps(count, current) {
		const last = count - 1;
		return { back: current > 0, next: current < last, submit: current >= last };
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
			let value = hasOwn(map, seg.v) ? map[seg.v] : '';
			if (value === null || value === undefined || typeof value === 'object') value = '';
			for (const f of Array.isArray(seg.f) ? seg.f : []) {
				if (!Array.isArray(f) || typeof f[0] !== 'string') continue;
				value = messageFilter(f[0], value, f.slice(1));
			}
			out += String(value);
		}
		return out;
	}

	// Stato della barra dei passaggi: done per i precedenti, current per quello attuale.
	// «Passo {current} di {total}». Forma compilata: messageText.
	function fillCounter(template, current, total) {
		const segments = compiledSegments(template);
		if (segments) return messageText(segments, { current, total });
		return String(template).split('{current}').join(String(current)).split('{total}').join(String(total));
	}

	function progressStates(count, index) {
		return Array.from({ length: count }, (_, i) => ({ done: i < index, current: i === index }));
	}

	// Stato di ogni voce della barra: kinds elenca 'step', 'code' o 'done' in ordine; codeAfter è il passaggio dopo cui sta il codice.
	// phase è {kind:'step', index}, {kind:'code'} o {kind:'done'}.
	function progressMarks(kinds, phase, codeAfter) {
		const list = Array.isArray(kinds) ? kinds : [];
		const now = phase || {};
		let stepNo = -1;
		return list.map((kind) => {
			if (kind === 'step') {
				stepNo += 1;
				if (now.kind === 'step') return { done: stepNo < now.index, current: stepNo === now.index };
				if (now.kind === 'code') return { done: stepNo <= codeAfter, current: false };
				return { done: true, current: false };
			}
			if (kind === 'code') {
				if (now.kind === 'step') return { done: now.index > codeAfter, current: false };
				if (now.kind === 'code') return { done: false, current: true };
				return { done: true, current: false };
			}
			if (kind === 'done') return { done: now.kind === 'done', current: now.kind === 'done' };
			return { done: false, current: false };
		});
	}

	// Posizione del contatore «Passo {current} di {total}»: con la barra dei passaggi conta le sue voci (codice e fine
	// compresi), senza barra i passaggi del modulo. Restituisce {current, total}, current da 1.
	function counterPosition(kinds, phase, codeAfter, count) {
		const list = Array.isArray(kinds) ? kinds : [];
		const now = phase || {};
		if (list.length === 0) {
			const index = now.kind === 'step' ? now.index : (now.kind === 'code' ? Math.min(codeAfter, count - 1) : count - 1);
			return { current: index + 1, total: count };
		}
		const at = progressMarks(list, now, codeAfter).findIndex((m) => m.current);
		return { current: (at === -1 ? list.length - 1 : at) + 1, total: list.length };
	}

	// Valori di un campo 'var:x' di una condizione: la variabile x, [] se manca.
	function varValues(vars, field) {
		if (typeof field !== 'string' || field.indexOf('var:') !== 0) return [];
		const map = vars || {};
		const name = field.slice(4);
		if (!hasOwn(map, name) || map[name] === null || map[name] === undefined) return [];
		return [String(map[name])];
	}

	// Sostituisce {var:x} nel modello con il valore della variabile; le variabili mancanti diventano ''.
	function fillVars(template, vars) {
		const map = vars || {};
		return String(template || '').replace(/\{var:([^{}]+)\}/g, (_, name) => {
			if (!hasOwn(map, name) || map[name] === null || map[name] === undefined) return '';
			return String(map[name]);
		});
	}

	// Valore mascherato come FormSubmission: email m***@d***.it, altro testo prima lettera e ***.
	function maskValue(value) {
		const text = String(value || '');
		if (text === '') return '';
		const at = text.lastIndexOf('@');
		if (at <= 0 || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(text)) return Array.from(text)[0] + '***';
		const domain = text.slice(at + 1);
		const dot = domain.lastIndexOf('.');
		return Array.from(text.slice(0, at))[0] + '***@' + Array.from(domain)[0] + '***' + (dot === -1 ? '' : domain.slice(dot));
	}

	// Segnaposto di un testo nel modulo: {var:x}, {field:x}, {field:x.value} (valori uniti con ", ") e {masked:x}.
	// valuesOf(name) dà i valori correnti del campo; gli altri segnaposto restano come sono.
	function fillTemplate(template, vars, valuesOf) {
		const read = typeof valuesOf === 'function' ? valuesOf : () => [];
		const joined = (name) => read(name).map(String).filter((v) => v !== '').join(', ');
		return fillVars(template, vars).replace(/\{(field|masked):([^{}]+)\}/g, (_, kind, key) => {
			if (kind === 'masked') return maskValue(joined(key));
			return joined(key.endsWith('.value') ? key.slice(0, -6) : key);
		});
	}

	// Condizione when di un campo rispetto ai valori dei campi: come FieldCondition::holds. values è {campo: [valori]}.
	function conditionHolds(when, values) {
		const map = values || {};
		const list = (Array.isArray(map[when.field]) ? map[when.field] : [])
			.map(String)
			.filter((v) => v.trim() !== '');
		const expected = Array.isArray(when.value) ? when.value : [when.value];
		const hit = list.some((v) => expected.includes(v));
		switch (when.is) {
			case 'filled': return list.length > 0;
			case 'empty': return list.length === 0;
			case 'equals':
			case 'in': return hit;
			case 'not_equals': return !hit;
			default: return false;
		}
	}

	// Chiave di @msg per i file scelti oltre i limiti del campo (numero, dimensione, estensione), null se vanno bene.
	// Il server rifà tutti i controlli, tipo reale compreso: qui si evita solo un invio inutile.
	function fileProblem(control) {
		if (!control || control.type !== 'file' || !control.files) return null;
		const files = Array.from(control.files);
		const maxFiles = Number(control.getAttribute('data-max-files')) || 1;
		const maxSize = Number(control.getAttribute('data-max-size')) || Infinity;
		const accept = (control.getAttribute('accept') || '').split(',').map((e) => e.trim().toLowerCase()).filter(Boolean);
		if (files.length > maxFiles) return 'fileCount';
		if (files.some((f) => f.size > maxSize)) return 'fileSize';
		const ext = (name) => {
			const dot = String(name).lastIndexOf('.');
			return dot < 0 ? '' : String(name).slice(dot).toLowerCase();
		};
		if (accept.length && files.some((f) => !accept.includes(ext(f.name)))) return 'fileType';
		return null;
	}

	// Messaggio di un controllo non valido, '' se è valido. Non usa reportValidity: il messaggio va nel modulo.
	function validationMessage(control) {
		const fileKey = fileProblem(control);
		if (fileKey) {
			const files = messageTable(control);
			return files && typeof files[fileKey] === 'string' && files[fileKey] !== '' ? files[fileKey] : FALLBACK_INVALID;
		}
		if (!control || control.checkValidity()) return '';
		const table = messageTable(control);
		const text = table ? table[messageKey(control)] : '';
		if (typeof text === 'string' && text !== '') return text;
		return control.validationMessage || FALLBACK_INVALID;
	}

	// Testi di @msg stampati dal server in data-nc-messages (JSON {chiave: testo}); null se mancano o non sono validi.
	function messageTable(control) {
		const raw = control.form && control.form.dataset ? control.form.dataset.ncMessages : '';
		if (!raw) return null;
		try {
			const table = JSON.parse(raw);
			return table && typeof table === 'object' ? table : null;
		} catch (err) {
			return null;
		}
	}

	// Il controllo è un gruppo di checkbox se altri checkbox condividono il suo name nello stesso modulo.
	function isCheckboxGroup(control) {
		if (control.type !== 'checkbox' || !control.form) return false;
		return Array.from(control.form.elements).filter((el) => el.type === 'checkbox' && el.name === control.name).length > 1;
	}

	// Chiave di @msg per il primo errore di validità del controllo, dalla ValidityState.
	function messageKey(control) {
		const v = control.validity || {};
		if (v.valueMissing) return isCheckboxGroup(control) ? 'choices' : 'required';
		if (v.typeMismatch) return control.type === 'url' ? 'url' : 'email';
		if (v.patternMismatch) return 'tel';
		if (v.tooLong) return 'length';
		if (v.rangeUnderflow || v.rangeOverflow) return control.type === 'date' ? 'dateRange' : 'range';
		if (v.stepMismatch) return 'decimals';
		if (v.badInput) return control.type === 'date' ? 'date' : 'number';
		return 'invalid';
	}

	// Errori {campo: messaggio} del server in lista {name, message}, nell'ordine ricevuto.
	function errorEntries(errors) {
		if (!errors || typeof errors !== 'object') return [];
		return Object.keys(errors)
			.filter((name) => typeof errors[name] === 'string')
			.map((name) => ({ name, message: errors[name] }));
	}

	// Imposta il nonce fresco nel FormData dell'invio.
	function mergeNonce(formData, nonce) {
		if (typeof nonce !== 'string' || nonce === '') throw new TypeError('invalid nonce');
		formData.set('_nc_nonce', nonce);
		return formData;
	}

	// Testo per l'utente da una risposta; response null vale per errore di rete.
	function messageFor(response, labels) {
		const l = labels || {};
		const text = response && typeof response.message === 'string' ? response.message : '';
		if (response && response.ok === true && response.status === 'done') return text || l.done || '';
		if (response && response.ok === true && response.status === 'otp') return text || l.otp || '';
		return text || l.error || FALLBACK_ERROR;
	}

	// Con più passaggi il browser non valida: lo script valida il passaggio corrente all'invio.
	// Modificatore e titolo del messaggio per il tipo di esito: done, error o sent. titles è {success, error}.
	function messageStatus(kind, titles) {
		const t = titles || {};
		if (kind === 'done') return { modifier: 'done', title: t.success || '' };
		if (kind === 'error') return { modifier: 'error', title: t.error || '' };
		if (kind === 'sent') return { modifier: 'sent', title: '' };
		return { modifier: '', title: '' };
	}

	function shouldNovalidate(steps) {
		return Number(steps) > 1;
	}

	// Azione di Avanti con la verifica OTP a metà modulo: 'send' sul passo che invia il codice,
	// 'verify' con il codice mostrato, null altrove. step è null senza verifica a metà modulo.
	function otpPhase(step, current, codeShown, verified) {
		if (!Number.isInteger(step)) return null;
		if (codeShown) return 'verify';
		if (!verified && current === step) return 'send';
		return null;
	}

	// Etichetta di Avanti per l'azione corrente.
	function nextLabel(phase, labels) {
		const l = labels || {};
		if (phase === 'send' && l.sendCode) return l.sendCode;
		if (phase === 'verify' && l.verify) return l.verify;
		return l.next || '';
	}

	// Risposta che fa ripartire la verifica a metà modulo: ticket o prova scaduti, consumati o di un altro indirizzo.
	function restartsOtp(response, otpStep) {
		return otpStep !== null && otpStep !== undefined && !!response && response.ok === false && response.code === 'otp_expired';
	}

	// Dopo un esito non ok il widget del captcha si azzera: i globali mancanti non fanno nulla.
	function captchaReset(provider, win) {
		const w = win || {};
		if (provider === 'recaptcha' || provider === 'recaptcha-v3') {
			if (w.grecaptcha && typeof w.grecaptcha.reset === 'function') w.grecaptcha.reset();
		} else if (provider === 'hcaptcha') {
			if (w.hcaptcha && typeof w.hcaptcha.reset === 'function') w.hcaptcha.reset();
		} else if (provider === 'turnstile') {
			if (w.turnstile && typeof w.turnstile.reset === 'function') w.turnstile.reset();
		} else if (provider === 'friendly') {
			const fc = w.frcaptcha;
			if (fc && typeof fc.getAllWidgets === 'function') {
				for (const widget of fc.getAllWidgets() || []) {
					if (widget && typeof widget.reset === 'function') widget.reset();
				}
			}
		}
	}

	// Token reCAPTCHA v3 per l'invio; '' se il globale manca o la chiave è vuota. Un errore del provider vale come token vuoto,
	// così il server risponde con il proprio messaggio.
	async function captchaToken(provider, sitekey, win) {
		const g = (win || {}).grecaptcha;
		if (provider !== 'recaptcha-v3' || !sitekey || !g || typeof g.execute !== 'function') return '';
		try {
			if (typeof g.ready === 'function') await new Promise((resolve) => g.ready(resolve));
			return String(await g.execute(sitekey, { action: CAPTCHA_ACTION }));
		} catch (err) {
			return '';
		}
	}

	// Byte UTF-8 di un carattere, per il tetto di 2000 byte dei campi nelle espressioni.
	const EXPR_FIELD_BYTES = 2000;
	const ENTITY_NAMES = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'" };

	// Testo cut ai primi max byte UTF-8, senza spezzare un carattere.
	function cutBytes(text, max) {
		let out = '';
		let used = 0;
		for (const ch of String(text)) {
			const cp = ch.codePointAt(0);
			const size = cp < 0x80 ? 1 : (cp < 0x800 ? 2 : (cp < 0x10000 ? 3 : 4));
			if (used + size > max) break;
			used += size;
			out += ch;
		}
		return out;
	}

	// Valore di un campo per le espressioni: lista (ogni voce cut a max caratteri) o null se vuota; altrimenti il primo valore o null.
	function formValue(list, isList, max) {
		const values = (Array.isArray(list) ? list : []).map((v) => Array.from(String(v)).slice(0, max).join(''));
		if (isList) return values.length > 0 ? values : null;
		return values.length > 0 ? values[0] : null;
	}

	// Spazi di PHP trim: " \t\n\r\0\x0B".
	function phpTrim(text) {
		return text.replace(/^[ \t\n\r\x00\x0B]+|[ \t\n\r\x00\x0B]+$/g, '');
	}

	// Come Stringify::plain: via i tag, decodifica delle entità, di nuovo via i tag, trim.
	function plainText(text) {
		if (text.indexOf('<') === -1 && text.indexOf('&') === -1) return text;
		const dropTags = (s) => s.replace(/<[^>]*>/g, '');
		const decoded = dropTags(text).replace(/&(amp|lt|gt|quot|apos);|&#(\d+);|&#x([0-9a-fA-F]+);/g, (all, name, dec, hex) => {
			if (name) return ENTITY_NAMES[name];
			const cp = dec !== undefined ? parseInt(dec, 10) : parseInt(hex, 16);
			return cp <= 0x10ffff ? String.fromCodePoint(cp) : all;
		});
		return phpTrim(dropTags(decoded));
	}

	// Testo di un valore come Stringify::text: null vuoto, true '1', false ''.
	function valueText(v) {
		if (v === null || v === undefined) return '';
		if (typeof v === 'boolean') return v ? '1' : '';
		return String(v);
	}

	function isMap(v) {
		return v !== null && typeof v === 'object' && !Array.isArray(v);
	}

	// Vuoto come Builtins::blank: null, lista vuota, testo vuoto dopo trim. Una mappa (il form) non è mai vuota, come nei casi condivisi.
	function exprBlank(v) {
		if (v === null || v === undefined) return true;
		if (Array.isArray(v)) return v.length === 0;
		if (typeof v === 'string') return phpTrim(v) === '';
		return false;
	}

	function exprFilled(v) {
		return !exprBlank(v) && v !== false;
	}

	// Testo numerico come is_numeric di PHP, senza spazi.
	function isNumericText(v) {
		return typeof v === 'string' && /^[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?$/.test(v);
	}

	function isScalarValue(v) {
		return typeof v === 'string' || typeof v === 'number';
	}

	// Verità di un testo o di un numero: '', '0', 'false' e zero sono falsi.
	function exprTruthy(v) {
		if (typeof v === 'string') return !['', '0', 'false'].includes(v);
		return v !== 0;
	}

	// Uguaglianza come Compare::equals.
	function valuesEqual(a, b) {
		if (a === null || b === null) return a === b;
		const numA = typeof a === 'number' || isNumericText(a);
		const numB = typeof b === 'number' || isNumericText(b);
		if (numA && numB && (typeof a === 'number' || typeof b === 'number')) return Number(a) === Number(b);
		if (typeof a === 'boolean' && typeof b === 'boolean') return a === b;
		if (typeof a === 'boolean' && isScalarValue(b)) return a === exprTruthy(b);
		if (typeof b === 'boolean' && isScalarValue(a)) return b === exprTruthy(a);
		if (typeof a === 'string' && typeof b === 'string') return a === b;
		if (Array.isArray(a) && Array.isArray(b)) return a.length === b.length && a.every((item, i) => valuesEqual(item, b[i]));
		return false;
	}

	// Appartenenza per in: la destra deve essere una lista, altrimenti falso.
	function exprContains(needle, list) {
		return Array.isArray(list) && list.some((item) => valuesEqual(needle, item));
	}

	// Campo di una mappa: stringhe cut a 2000 byte; altrimenti null se non è testo, numero, bool o lista di questi.
	function exprField(obj, name) {
		if (!isMap(obj) || !hasOwn(obj, name)) return null;
		const v = obj[name];
		if (typeof v === 'string') return cutBytes(v, EXPR_FIELD_BYTES);
		if (typeof v === 'number' || typeof v === 'boolean') return v;
		if (Array.isArray(v) && v.every((x) => typeof x === 'string' || typeof x === 'number' || typeof x === 'boolean')) {
			return v.map((x) => (typeof x === 'string' ? cutBytes(x, EXPR_FIELD_BYTES) : x));
		}
		return null;
	}

	// Radice: form è la mappa dei campi, var le variabili (null se non ce ne sono).
	function exprRoot(name, ctx) {
		if (name === 'form') return ctx.form;
		if (name === 'var') return Object.keys(ctx.vars).length === 0 ? null : ctx.vars;
		return null;
	}

	function evalBinary(node, ctx) {
		const left = () => evalNode(node.l, ctx);
		const right = () => evalNode(node.r, ctx);
		switch (node.op) {
			case 'and': return exprFilled(left()) && exprFilled(right());
			case 'or': return exprFilled(left()) || exprFilled(right());
			case '==': return valuesEqual(left(), right());
			case '!=': return !valuesEqual(left(), right());
			case 'in': return exprContains(left(), right());
			case 'not in': return !exprContains(left(), right());
			default: throw new Error('Expr: unknown operator "' + node.op + '".');
		}
	}

	function evalCall(node, ctx) {
		const args = Array.isArray(node.args) ? node.args : [];
		if ((node.name === 'filled' || node.name === 'empty') && args.length === 1) {
			const value = exprFilled(evalNode(args[0], ctx));
			return node.name === 'filled' ? value : !value;
		}
		throw new Error('Expr: unknown function or wrong arguments "' + node.name + '".');
	}

	// lower e upper: liste e null restano null, testo ripulito dai tag e in minuscolo o maiuscolo.
	function evalFilter(node, ctx) {
		const args = Array.isArray(node.args) ? node.args : [];
		if ((node.name !== 'lower' && node.name !== 'upper') || args.length > 0) {
			throw new Error('Expr: unknown filter "' + node.name + '".');
		}
		const subject = evalNode(node.x, ctx);
		if (subject === null || subject === '') return subject;
		if (Array.isArray(subject)) return null;
		const text = plainText(valueText(subject));
		return node.name === 'lower' ? text.toLowerCase() : text.toUpperCase();
	}

	// Interprete del Codec: stesso risultato dell'Evaluator PHP. Un nodo o un operatore sconosciuto lancia.
	function evalNode(node, ctx) {
		if (node === null || typeof node !== 'object') throw new TypeError('Expr: invalid node.');
		switch (node.k) {
			case 'lit': return node.v;
			case 'list': return node.items.map((item) => evalNode(item, ctx));
			case 'root': return exprRoot(node.name, ctx);
			case 'member': return exprField(evalNode(node.o, ctx), node.name);
			case 'unary':
				if (node.op !== 'not') throw new Error('Expr: unknown operator "' + node.op + '".');
				return !exprFilled(evalNode(node.x, ctx));
			case 'binary': return evalBinary(node, ctx);
			case 'call': return evalCall(node, ctx);
			case 'filter': return evalFilter(node, ctx);
			default: throw new Error('Expr: unknown node "' + node.k + '".');
		}
	}

	// Nomi dei campi letti dall'albero come radice.nome (radice form o var).
	function memberNames(node, root, out) {
		if (Array.isArray(node)) {
			for (const item of node) memberNames(item, root, out);
			return out;
		}
		if (node === null || typeof node !== 'object') return out;
		if (node.k === 'member' && node.o && node.o.k === 'root' && node.o.name === root) out.add(node.name);
		for (const key of ['o', 'x', 'l', 'r', 'items', 'args']) memberNames(node[key], root, out);
		return out;
	}

	// Valore dell'espressione sui campi del form e le variabili; lancia per nodi o operatori sconosciuti.
	function exprEval(ast, form, vars) {
		return evalNode(ast, { form: isMap(form) ? form : {}, vars: isMap(vars) ? vars : {} });
	}

	// Vero se l'espressione vale true; falso anche quando lancia.
	function exprHolds(ast, form, vars) {
		try {
			return exprEval(ast, form, vars) === true;
		} catch (err) {
			return false;
		}
	}

	// Controlli ancora al valore della pagina: nessuno li ha cambiati.
	function untouched(controls) {
		return controls.every((c) => {
			if (c.type === 'checkbox' || c.type === 'radio') return c.checked === c.defaultChecked;
			if (c.options) {
				const initial = Array.from(c.options).find((o) => o.defaultSelected) || c.options[0];
				return !initial || c.value === initial.value;
			}
			return c.value === c.defaultValue;
		});
	}

	// Gruppo senza nulla da mostrare: ogni elemento dopo la legend è nascosto o contiene solo un campo hidden.
	function groupEmpty(items) {
		return items.every((el) => el.tagName === 'LEGEND' || el.hidden
			|| (el.children.length === 1 && el.children[0].type === 'hidden'));
	}

	const api = {
		groupEmpty,
		visibleSteps,
		untouched,
		progressStates,
		fillCounter,
		messageText,
		counterPosition,
		progressMarks,
		varValues,
		fillVars,
		maskValue,
		fillTemplate,
		conditionHolds,
		fileProblem,
		validationMessage,
		shouldNovalidate,
		errorEntries,
		mergeNonce,
		messageFor,
		messageStatus,
		otpPhase,
		nextLabel,
		restartsOtp,
		captchaReset,
		captchaToken,
		exprEval,
		exprHolds,
		cutBytes,
		formValue,
	};

	function setup(form) {
		const nonceUrl = form.getAttribute('data-nonce-url');
		// Anteprima firmata: l'invio va all'istantanea, che non usa il nonce.
		const preview = form.getAttribute('data-preview') === '1';
		if (!nonceUrl && !preview) return;
		const action = form.getAttribute('action') || location.href;
		const count = parseInt(form.getAttribute('data-steps') || '1', 10) || 1;
		const multi = count > 1;
		const otpAttr = form.getAttribute('data-otp-step');
		const otpStep = otpAttr !== null && /^\d+$/.test(otpAttr) && Number(otpAttr) < count - 1 ? Number(otpAttr) : null;
		// Il codice segue il passaggio otpStep, o l'ultimo passaggio se la verifica è all'invio.
		const codeAfter = otpStep !== null ? otpStep : count - 1;
		const otpField = form.getAttribute('data-otp-field') || '';
		const steps = Array.from(form.querySelectorAll('.nc-native-form__step'));
		const progress = Array.from(form.querySelectorAll('.nc-native-form__progress-item'));
		const kinds = progress.map((item) => item.getAttribute('data-progress') || '');
		const conditional = Array.from(form.querySelectorAll('[data-nc-when]'));
		const groups = Array.from(form.querySelectorAll('.nc-native-form__group'));
		const nav = form.querySelector('.nc-native-form__nav');
		const back = form.querySelector('[data-action="back"]');
		// Il testo del pulsante sta nello span .nc-native-form__button-label se c'è (con l'icona accanto), altrimenti nel pulsante.
		const buttonText = (button) => {
			const span = button.querySelector('.nc-native-form__button-label');
			return span ? span.textContent : button.textContent;
		};
		const setButtonText = (button, text) => {
			const span = button.querySelector('.nc-native-form__button-label');
			if (span) span.textContent = text;
			else button.textContent = text;
		};
		const backDefault = back ? buttonText(back) : '';
		const counter = form.querySelector('.nc-native-form__counter');
		// Testo di Indietro: quello del passo o del codice, altrimenti backLabel.
		const setBackLabel = (label) => {
			if (back) setButtonText(back, label || backDefault);
		};
		const next = form.querySelector('[data-action="next"]');
		const submit = form.querySelector('button[type="submit"]');
		const labels = {
			error: form.getAttribute('data-error-label') || '',
			sendCode: form.getAttribute('data-send-label') || '',
			verify: form.getAttribute('data-verify-label') || '',
			next: next ? buttonText(next) : '',
		};
		const otp = form.querySelector('.nc-native-form__otp');
		const otpInput = form.querySelector('input[name="_nc_code"]');
		const ticketInput = form.querySelector('input[name="_nc_ticket"]');
		const proofInput = form.querySelector('input[name="_nc_proof"]');
		const ctxInput = form.querySelector('input[name="_nc_ctx"]');
		const message = form.querySelector('.nc-native-form__message');
		const success = form.querySelector('.nc-native-form__success');
		const resendBtn = form.querySelector('.nc-native-form__resend');
		const resendLabel = resendBtn ? resendBtn.textContent : '';
		const resendWait = resendBtn ? resendBtn.getAttribute('data-wait-label') || '' : '';
		const resendAfter = resendBtn ? parseInt(resendBtn.getAttribute('data-after') || '0', 10) || 0 : 0;
		const titles = {
			success: form.getAttribute('data-success-title') || '',
			error: form.getAttribute('data-error-title') || '',
		};
		const captcha = form.querySelector('.nc-native-form__captcha');
		const provider = captcha ? captcha.getAttribute('data-captcha') || '' : '';
		const sitekey = captcha ? captcha.getAttribute('data-sitekey') || '' : '';
		const fields = () => Array.from(form.querySelectorAll('.nc-native-form__field'));
		let current = 0;
		let busy = false;
		let otpMode = false;
		let codeShown = false;
		let verified = false;
		let vars = {};
		let resendTimer = null;

		// Messaggio dell'esito: il titolo sta in un elemento strong (mai innerHTML), la classe dice il tipo.
		const say = (text, kind) => {
			if (!message) return;
			const status = api.messageStatus(kind, { success: titles.success, error: titles.error });
			const shown = text || '';
			message.className = 'nc-native-form__message' + (status.modifier && shown ? ' nc-native-form__message--' + status.modifier : '');
			if (!status.title || !shown) {
				message.textContent = shown;
				return;
			}
			const strong = document.createElement('strong');
			strong.className = 'nc-native-form__message-title';
			strong.textContent = status.title;
			message.textContent = '';
			message.append(strong, ' ' + shown);
		};
		// Modulo composto senza nc/form-step: il passo unico è il modulo stesso.
		const stepEl = (index) => steps.find((s) => Number(s.getAttribute('data-step')) === index) || (steps.length === 0 && index === 0 ? form : null);
		const firstControl = (scope) => (scope ? scope.querySelector(CONTROL) : null);
		// Campo email della verifica: diventa di sola lettura dopo la verifica del codice.
		const otpControl = () => {
			const field = otpField ? fields().find((f) => f.getAttribute('data-field') === otpField) : null;
			return field ? firstControl(field) : null;
		};
		const phaseNow = () => api.otpPhase(otpStep, current, codeShown, verified);

		// Valori inviati di un campo: testo e select, e i controlli spuntati di checkbox e radio. Non contano quelli disabilitati.
		const valuesOf = (name) => Array.from(form.elements)
			.filter((el) => (el.name === name || el.name === name + '[]') && !el.disabled)
			.filter((el) => !((el.type === 'checkbox' || el.type === 'radio') && !el.checked))
			.map((el) => el.value);

		// Valori di una condizione: 'var:x' legge le variabili della verifica, gli altri campi i valori inviati.
		const valuesFor = (name) => (typeof name === 'string' && name.indexOf('var:') === 0 ? api.varValues(vars, name) : valuesOf(name));

		// Espressione: campi letti dall'albero come form.nome e var.nome, con formValue; il tetto per campo è in max.
		const exprHoldsFor = (spec) => {
			const formValues = {};
			for (const name of memberNames(spec.ast, 'form', new Set())) {
				const isList = Array.from(form.elements).some((el) => el.name === name + '[]');
				const max = spec.max && spec.max[name] ? spec.max[name] : Infinity;
				formValues[name] = api.formValue(valuesOf(name), isList, max);
			}
			const varMap = {};
			// Tutte le variabili ricevute, come sul server: filled(var) vale anche per quelle non lette dall'albero.
			for (const name of Object.keys(vars || {})) {
				const value = api.formValue(api.varValues(vars, 'var:' + name), false, Infinity);
				if (value !== null) varMap[name] = value;
			}
			return api.exprHolds(spec.ast, formValues, varMap);
		};

		// Campi con condizione su un altro campo: mostra o nasconde il campo e ne disabilita i controlli quando la condizione è falsa.
		function applyConditions() {
			for (const wrap of conditional) {
				let when = null;
				try {
					when = JSON.parse(wrap.getAttribute('data-nc-when') || 'null');
				} catch (err) {
					when = null;
				}
				let holds = true;
				if (when && when.ast) {
					holds = exprHoldsFor(when);
				} else if (when) {
					holds = api.conditionHolds(when, { [when.field]: valuesFor(when.field) });
				}
				wrap.hidden = !holds;
				for (const c of wrap.querySelectorAll('input, select, textarea')) c.disabled = !holds;
			}
			// Un gruppo con tutti i campi nascosti sparisce con la sua legend, e la numerazione lo salta.
			for (const group of groups) group.hidden = api.groupEmpty(Array.from(group.children));
		}

		// Precompila i campi vuoti e abilitati con i valori della verifica; mai password né il campo del codice.
		// Un campo fermo al suo valore iniziale (value, data-nc-initial) conta come vuoto.
		function applyPrefill(prefill) {
			const map = prefill && typeof prefill === 'object' ? prefill : {};
			for (const field of fields()) {
				const name = field.getAttribute('data-field') || '';
				if (!hasOwn(map, name) || name === otpField) continue;
				const wanted = Array.isArray(map[name]) ? map[name].map(String) : [String(map[name])];
				const controls = Array.from(field.querySelectorAll(CONTROL))
					.filter((c) => !c.disabled && c.type !== 'password' && c.type !== 'file');
				const choices = controls.filter((c) => c.type === 'radio' || c.type === 'checkbox');
				const free = field.hasAttribute('data-nc-initial') && api.untouched(controls);
				if (choices.some((c) => wanted.includes(c.value)) && (free || !choices.some((c) => c.checked))) {
					for (const c of choices) c.checked = wanted.includes(c.value);
				}
				for (const c of controls) {
					if (choices.includes(c)) continue;
					if ((c.value !== '' && !free) || !wanted[0]) continue;
					// Un valore fuori dalle opzioni svuoterebbe la select.
					if (c.options && !Array.from(c.options).some((o) => o.value === wanted[0])) continue;
					c.value = wanted[0];
				}
			}
		}

		// Testi con segnaposto {var:x}: il testo è sempre textContent, mai HTML.
		function renderNotes() {
			for (const note of form.querySelectorAll('.nc-native-form__note-text')) {
				const template = note.getAttribute('data-nc-template');
				if (template === null) continue;
				note.textContent = api.fillTemplate(template, vars, valuesOf);
			}
		}

		// Etichetta di Avanti secondo l'azione del passo corrente.
		function syncNext() {
			if (next) setButtonText(next, api.nextLabel(phaseNow(), labels));
		}

		// Barra dei passaggi per la fase: il passaggio, il codice o la fine.
		function paintProgress(phase) {
			if (counter) {
				const pos = api.counterPosition(kinds, phase, codeAfter, count);
				counter.textContent = api.fillCounter(counter.getAttribute('data-template') || '', pos.current, pos.total);
			}
			const marks = api.progressMarks(kinds, phase, codeAfter);
			progress.forEach((item, i) => {
				const s = marks[i] || { done: false, current: false };
				item.classList.toggle('is-done', s.done);
				if (s.current) item.setAttribute('aria-current', 'step');
				else item.removeAttribute('aria-current');
			});
		}

		// Cambio di passaggio: beforestep si può annullare, step segue il cambio. Il passo iniziale non emette nulla.
		function showStep(index) {
			const previous = current;
			const changed = index !== previous;
			if (changed && !emit(form, 'nc-native-form:beforestep', { index, previous }, true)) return false;
			current = index;
			for (const step of steps) step.hidden = Number(step.getAttribute('data-step')) !== index;
			const shown = stepEl(index);
			setBackLabel(shown ? shown.getAttribute('data-back-label') : null);
			const state = api.visibleSteps(count, index);
			if (back) back.hidden = !state.back;
			if (next) next.hidden = !state.next;
			if (submit) submit.hidden = !state.submit;
			paintProgress({ kind: 'step', index });
			syncNext();
			if (changed) emit(form, 'nc-native-form:step', { index, previous }, false);
			return true;
		}

		// Valida i controlli di un ambito: il messaggio va nel campo con aria-invalid, il primo prende il fuoco.
		function checkScope(scope) {
			clearErrors();
			const controls = scope ? Array.from(scope.querySelectorAll(CONTROL)) : [];
			let first = null;
			for (const c of controls) {
				const text = api.validationMessage(c);
				if (!text) continue;
				first = first || c;
				const field = c.closest('.nc-native-form__field');
				const p = field ? field.querySelector('.nc-native-form__error') : null;
				if (p) {
					p.textContent = text;
					p.hidden = false;
				}
				c.setAttribute('aria-invalid', 'true');
			}
			if (first) first.focus();
			return !first;
		}

		// Ricontrolla un controllo con errore: aggiorna il suo messaggio o lo toglie.
		function revalidate(control) {
			const field = control.closest('.nc-native-form__field');
			const p = field ? field.querySelector('.nc-native-form__error') : null;
			const text = api.validationMessage(control);
			if (p) {
				p.textContent = text;
				p.hidden = text === '';
			}
			if (text) control.setAttribute('aria-invalid', 'true');
			else control.removeAttribute('aria-invalid');
		}

		// Valida i campi del passaggio corrente.
		function stepValid() {
			return checkScope(stepEl(current));
		}

		// Avanti: valida solo i campi del passaggio corrente.
		function goNext() {
			if (current >= count - 1) return false;
			if (!stepValid()) return false;
			if (!showStep(current + 1)) return false;
			const control = firstControl(stepEl(current));
			if (control) control.focus();
			return true;
		}

		// Avanti con la verifica OTP a metà modulo: invia il codice o verifica, altrimenti passa oltre.
		function advance() {
			const phase = phaseNow();
			if (phase === 'send') sendCode();
			else if (phase === 'verify') verifyCode();
			else goNext();
		}

		function clearErrors() {
			for (const p of form.querySelectorAll('.nc-native-form__error')) {
				p.textContent = '';
				p.hidden = true;
			}
			for (const c of form.querySelectorAll('[aria-invalid]')) c.removeAttribute('aria-invalid');
		}

		// Mostra gli errori sui campi e torna al primo passaggio con errore.
		// Ritorna se un campo è stato trovato e gli errori senza campo.
		function showErrors(entries) {
			const named = new Set();
			const orphans = [];
			for (const { name, message: text } of entries) {
				const field = fields().find((f) => f.getAttribute('data-field') === name);
				if (!field) {
					orphans.push(text);
					continue;
				}
				named.add(name);
				const p = field.querySelector('.nc-native-form__error');
				if (p) {
					p.textContent = text;
					p.hidden = false;
				}
				const control = firstControl(field);
				if (control) control.setAttribute('aria-invalid', 'true');
			}
			const first = fields().find((f) => named.has(f.getAttribute('data-field'))) || null;
			if (first) {
				const step = first.closest('.nc-native-form__step');
				if (multi && step) showStep(Number(step.getAttribute('data-step')));
				const control = firstControl(first);
				if (control) control.focus();
			}
			return { first: !!first, orphans };
		}

		function setBusy(on) {
			busy = on;
			if (submit) submit.disabled = on;
			if (next) next.disabled = on;
		}

		// Timer del pulsante di reinvio: ferma il conteggio e nasconde il pulsante.
		function stopTimer() {
			if (resendTimer !== null) {
				clearInterval(resendTimer);
				resendTimer = null;
			}
		}

		function stopResend() {
			stopTimer();
			if (resendBtn) {
				resendBtn.hidden = true;
				resendBtn.disabled = false;
				resendBtn.textContent = resendLabel;
			}
		}

		// Ogni codice mostrato fa ripartire il conteggio: il pulsante è disabilitato fino a zero.
		function startResend() {
			stopResend();
			if (!resendBtn || resendAfter <= 0) return;
			let left = resendAfter;
			const paint = () => {
				resendBtn.hidden = false;
				resendBtn.disabled = left > 0;
				const waitSegments = compiledSegments(resendWait);
				const waitText = waitSegments ? messageText(waitSegments, { seconds: left }) : resendWait.split('{seconds}').join(String(left));
				resendBtn.textContent = left > 0 && resendWait !== '' ? waitText : resendLabel;
			};
			paint();
			resendTimer = setInterval(() => {
				left -= 1;
				paint();
				if (left <= 0) stopTimer();
			}, 1000);
		}

		// Passa al codice OTP: nasconde i passaggi e abilita il campo del codice.
		function enterOtp(ticket, text) {
			otpMode = true;
			if (ticketInput) ticketInput.value = ticket;
			for (const step of steps) step.hidden = true;
			// Il pulsante di invio resta: serve a inviare il codice. Spariscono solo Avanti e Indietro.
			if (nav) nav.hidden = false;
			if (back) back.hidden = true;
			if (next) next.hidden = true;
			if (submit) submit.hidden = false;
			if (otp) otp.hidden = false;
			if (otpInput) {
				otpInput.disabled = false;
				otpInput.focus();
			}
			paintProgress({ kind: 'code' });
			startResend();
			if (text) say(text, 'sent');
		}

		// Codice inviato con la verifica a metà modulo: nasconde il passo, abilita il codice, Avanti diventa Verifica.
		function enterCode(ticket, text) {
			codeShown = true;
			otpMode = true;
			if (ticketInput) ticketInput.value = ticket;
			for (const step of steps) step.hidden = true;
			if (nav) nav.hidden = false;
			if (back) back.hidden = false;
			setBackLabel(back ? back.getAttribute('data-code-label') : null);
			if (next) next.hidden = false;
			if (submit) submit.hidden = true;
			if (otp) otp.hidden = false;
			if (otpInput) {
				otpInput.disabled = false;
				otpInput.focus();
			}
			paintProgress({ kind: 'code' });
			startResend();
			syncNext();
			if (text) say(text, 'sent');
		}

		// Indietro dal codice: torna al passo della verifica e azzera ticket e prova.
		function leaveCode() {
			codeShown = false;
			otpMode = false;
			stopResend();
			if (ticketInput) ticketInput.value = '';
			if (proofInput) proofInput.value = '';
			if (otpInput) {
				otpInput.value = '';
				otpInput.disabled = true;
			}
			if (otp) otp.hidden = true;
			clearErrors();
			say('');
			showStep(otpStep);
		}

		// Codice verificato: il ticket diventa la prova, l'email si blocca, si precompila e si passa al passo successivo.
		function markVerified(response) {
			codeShown = false;
			verified = true;
			otpMode = false;
			stopResend();
			vars = response && response.vars && typeof response.vars === 'object' ? response.vars : {};
			if (proofInput && ticketInput) proofInput.value = ticketInput.value;
			// L'invio finale porta solo la prova: con _nc_ticket il server userebbe il flusso classico.
			if (ticketInput) ticketInput.value = '';
			const email = otpControl();
			if (email) email.readOnly = true;
			if (otpInput) {
				otpInput.value = '';
				otpInput.disabled = true;
			}
			if (otp) otp.hidden = true;
			applyPrefill(response && response.prefill);
			applyConditions();
			renderNotes();
			showStep(otpStep + 1);
			const control = firstControl(stepEl(current));
			if (control) control.focus();
		}

		// Prova scaduta o già usata: si torna al passo del codice con l'email di nuovo modificabile. I dati restano.
		function restartOtp(text) {
			verified = false;
			const email = otpControl();
			if (email) email.readOnly = false;
			leaveCode();
			say(text, 'error');
		}

		// Esito finale: resetta e nasconde i campi. Con il blocco di successo lo mostra al posto del testo.
		function finish(text) {
			// Segnaposto nei testi del blocco di successo, con i valori prima del reset: {field:x}, {masked:x}, {var:x}.
			if (success) fillSuccess();
			form.reset();
			otpMode = false;
			codeShown = false;
			verified = false;
			stopResend();
			const email = otpControl();
			if (email) email.readOnly = false;
			for (const step of steps) step.hidden = true;
			if (nav) nav.hidden = true;
			if (otp) otp.hidden = true;
			// Figli nc/form-part (titolo, introduzione, link del modulo): spariscono con i campi.
			for (const part of form.querySelectorAll('.nc-native-form__part')) part.hidden = true;
			if (otpInput) otpInput.disabled = true;
			paintProgress({ kind: 'done' });
			if (success) {
				success.hidden = false;
				success.focus();
				say('');
				return;
			}
			say(text, 'done');
		}

		// Testi del blocco di successo: ogni nodo di testo con un segnaposto si riempie da textContent, mai HTML.
		// Il modello originale resta sul nodo, così un secondo invio riparte dai segnaposto.
		const successTemplates = new Map();
		function fillSuccess() {
			const walker = document.createTreeWalker(success, NodeFilter.SHOW_TEXT);
			for (let node = walker.nextNode(); node; node = walker.nextNode()) {
				if (!successTemplates.has(node)) {
					if (node.nodeValue.indexOf('{') === -1) continue;
					successTemplates.set(node, node.nodeValue);
				}
				node.nodeValue = api.fillTemplate(successTemplates.get(node), vars, valuesOf);
			}
		}

		function otpPayload() {
			const data = new FormData();
			data.append('_nc_ctx', ctxInput ? ctxInput.value : '');
			data.append('_nc_ticket', ticketInput ? ticketInput.value : '');
			data.append('_nc_code', otpInput ? otpInput.value : '');
			return data;
		}

		// Verifica del codice a metà modulo: ticket, codice, contesto, honeypot e valore del campo email.
		function verifyPayload() {
			const data = otpPayload();
			data.append('_nc_otp', 'verify');
			const hp = form.querySelector('input[name="_nc_hp"]');
			data.append('_nc_hp', hp ? hp.value : '');
			const email = otpControl();
			if (email && email.name) data.append(email.name, email.value);
			return data;
		}

		async function fetchNonce() {
			const res = await fetch(nonceUrl, { headers: { Accept: 'application/json' } });
			const data = await res.json();
			if (!res.ok || !data) throw new Error('nonce not available');
			return data.nonce;
		}

		// Risposta del server con il suo stato HTTP: un 422 mostra il messaggio nel modulo.
		async function postForm(data) {
			const res = await fetch(action, {
				method: 'POST',
				body: data,
				headers: { Accept: 'application/json', 'X-Nucleo-Form': '1' },
			});
			const body = await res.json();
			return body && typeof body === 'object' ? Object.assign({}, body, { httpStatus: res.status }) : body;
		}

		// Token reCAPTCHA v3 nel FormData prima dell'invio; gli altri provider mettono il proprio campo da soli.
		async function withCaptcha(data) {
			if (provider === 'recaptcha-v3') data.set('g-recaptcha-response', await api.captchaToken(provider, sitekey, window));
			return data;
		}

		function handle(response) {
			const ok = !!response && response.ok === true;
			if (!ok && provider) api.captchaReset(provider, window);
			// Errore del server o di rete (response null): il modulo mostra comunque il suo messaggio.
			if (!ok) {
				const code = response && typeof response.code === 'string' ? response.code : 'network';
				const errors = Object.fromEntries(api.errorEntries(response && response.ok === false ? response.errors : null).map((e) => [e.name, e.message]));
				emit(form, 'nc-native-form:error', { code, message: api.messageFor(response, labels), errors }, false);
			}
			if (ok && response.status === 'code' && typeof response.ticket === 'string') {
				enterCode(response.ticket, api.messageFor(response, labels));
				return;
			}
			if (ok && response.status === 'verified') {
				markVerified(response);
				return;
			}
			if (ok && response.status === 'otp' && typeof response.ticket === 'string') {
				enterOtp(response.ticket, api.messageFor(response, labels));
				return;
			}
			if (ok && response.status === 'done') {
				const redirect = typeof response.redirect === 'string' ? response.redirect : '';
				emit(form, 'nc-native-form:success', { status: response.status, message: api.messageFor(response, labels), redirect }, false);
				if (redirect !== '') {
					window.location.assign(redirect);
					return;
				}
				finish(api.messageFor(response, labels));
				return;
			}
			if (api.restartsOtp(response, otpStep)) {
				restartOtp(api.messageFor(response, labels));
				return;
			}
			const shown = showErrors(api.errorEntries(response && response.ok === false ? response.errors : null));
			// Con 422 il messaggio generale è sempre quello del server, anche se gli errori stanno sui campi.
			if (response && response.httpStatus === 422) say(api.messageFor(response, labels), 'error');
			else if (shown.orphans.length) say(shown.orphans.join(' '), 'error');
			else if (!shown.first) say(api.messageFor(response, labels), 'error');
		}

		// Invio: valida il passaggio corrente (o il codice OTP) con i messaggi nel modulo, poi nonce fresco e POST.
		function validateCurrent() {
			return checkScope(otpMode ? otp : stepEl(current));
		}

		// Nonce fresco e POST: ritorna la risposta, null per errore di rete.
		async function request(data) {
			setBusy(true);
			let response = null;
			try {
				if (!preview) mergeNonce(data, await fetchNonce());
				response = await postForm(data);
			} catch (err) {
				response = null;
			}
			setBusy(false);
			return response;
		}

		// Invio: nonce fresco, poi POST con header X-Nucleo-Form. In OTP solo i dati del codice.
		async function send() {
			if (!emit(form, 'nc-native-form:beforesubmit', { phase: 'form' }, true)) return;
			clearErrors();
			say('');
			const data = otpMode ? otpPayload() : await withCaptcha(new FormData(form));
			handle(await request(data));
		}

		// Avanti sul passo della verifica: valida il passo, poi chiede l'invio del codice.
		async function sendCode() {
			if (!stepValid()) return;
			if (!emit(form, 'nc-native-form:beforesubmit', { phase: 'send' }, true)) return;
			clearErrors();
			say('');
			const data = new FormData(form);
			data.set('_nc_otp', 'send');
			handle(await request(await withCaptcha(data)));
		}

		// Avanti con il codice mostrato: valida il codice, poi lo verifica.
		async function verifyCode() {
			if (!validateCurrent()) return;
			if (!emit(form, 'nc-native-form:beforesubmit', { phase: 'verify' }, true)) return;
			clearErrors();
			say('');
			handle(await request(verifyPayload()));
		}

		// Reinvio con la verifica all'invio: si svuota il ticket e si rimanda tutto il modulo, con il captcha.
		async function resendWhole() {
			otpMode = false;
			stopResend();
			if (ticketInput) ticketInput.value = '';
			if (otpInput) {
				otpInput.value = '';
				otpInput.disabled = true;
			}
			if (otp) otp.hidden = true;
			if (multi) showStep(current);
			else for (const step of steps) step.hidden = false;
			await send();
		}

		form.classList.add('is-enhanced');
		if (back) back.type = 'button';
		if (next) next.type = 'button';
		if (resendBtn) resendBtn.type = 'button';
		if (multi) showStep(0);
		if (api.shouldNovalidate(count)) form.setAttribute('novalidate', '');
		applyConditions();
		renderNotes();
		form.addEventListener('input', applyConditions);
		form.addEventListener('change', applyConditions);
		form.addEventListener('input', renderNotes);
		form.addEventListener('change', renderNotes);
		// Controlli con errore: si ricontrollano a ogni modifica; con validate-on=blur anche all'uscita dal campo digitato.
		form.addEventListener('input', (event) => {
			const target = event.target;
			if (target && target.hasAttribute && target.hasAttribute('aria-invalid')) revalidate(target);
		});
		form.addEventListener('change', (event) => {
			const target = event.target;
			if (target && target.hasAttribute && target.hasAttribute('aria-invalid')) revalidate(target);
		});
		if (form.getAttribute('data-validate-on') === 'blur') {
			const typed = new WeakSet();
			form.addEventListener('input', (event) => {
				if (event.target) typed.add(event.target);
			});
			form.addEventListener('focusout', (event) => {
				if (event.target && typed.has(event.target)) revalidate(event.target);
			});
		}
		if (otp && !otp.hidden) enterOtp(ticketInput ? ticketInput.value : '', '');
		else if (otpInput) otpInput.disabled = true;

		form.addEventListener('submit', (event) => {
			event.preventDefault();
			if (busy) return;
			if (codeShown) {
				verifyCode();
				return;
			}
			if (!otpMode && multi && current < count - 1) {
				advance();
				return;
			}
			if (!validateCurrent()) return;
			send();
		});
		if (back) back.addEventListener('click', () => prevStep());
		if (next) next.addEventListener('click', () => nextStep());
		if (resendBtn) {
			resendBtn.addEventListener('click', () => {
				if (busy || resendBtn.disabled) return;
				// Codice a metà modulo: si rimanda il solo invio del codice. Codice all'invio: si rimanda tutto il modulo.
				if (codeShown && otpStep !== null) sendCode();
				else if (otpMode && otpStep === null) resendWhole();
			});
		}

		// Metodi per lo script del sito: goTo, Avanti, Indietro, invio e passo corrente. Ritornano un booleano.
		function goToStep(index) {
			if (!Number.isInteger(index) || index < 0 || index >= count) return false;
			if (index < current) return showStep(index);
			if (index === current + 1) return goNext();
			return false;
		}

		// Avanti: stesso percorso del pulsante, con la verifica OTP a metà modulo.
		function nextStep() {
			if (busy) return false;
			advance();
			return true;
		}

		// Indietro: stesso percorso del pulsante, dal codice torna al passo della verifica.
		function prevStep() {
			if (busy) return false;
			if (codeShown) {
				leaveCode();
				return true;
			}
			return current > 0 && showStep(current - 1);
		}

		function submitForm() {
			form.requestSubmit();
			return true;
		}

		form.ncNativeForm = { goTo: goToStep, next: nextStep, prev: prevStep, submit: submitForm, current: () => current };
		emit(form, 'nc-native-form:ready', {}, false);
	}

	function init() {
		for (const form of document.querySelectorAll('form.nc-native-form')) setup(form);
	}

	if (typeof module !== 'undefined') module.exports = api;
	if (typeof document !== 'undefined') {
		if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
		else init();
	}
})();
