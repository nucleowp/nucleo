/**
 * Strumenti, scheda CSV: funzioni pure dell'import/export CSV dei contenuti (ability nucleo/content-csv-*).
 * Nei test (node --test) si esportano con module.exports; nel browser stanno su window.nucleoToolsCsv,
 * dove tools-csv-import.js e tools-csv-export.js aggiungono ImportWizard ed ExportCard.
 *
 * Tipi usati nei commenti:
 * - Column: { id, label, group, fieldType, required, multiple, exportOnly } (content-csv-columns).
 * - Group: { label, columns: Column[] }.
 * - choices: string[] allineato a headers; ogni voce è un id di colonna o SKIP ("Do not import").
 */
( function () {
	'use strict';

	const root = typeof window !== 'undefined' ? window : {};

	const LIMITS = {
		maxBytes: 50 * 1024 * 1024, // come CsvJobs::MAX_BYTES
		chunkBytes: 1024 * 1024, // byte grezzi per pezzo di content-csv-open
		importLimit: 100, // righe per blocco di content-csv-import
		exportLimit: 500, // elementi per blocco di content-csv-export
		errorRows: 200, // righe di errore mostrate in tabella
	};
	const SKIP = '';
	const STATUSES = [ 'publish', 'draft', 'pending', 'private', 'future' ];
	const NEW_STATUSES = [ 'draft', 'pending', 'publish', 'private' ];
	const MODES = [ 'create', 'update', 'both' ];
	const DELIMITERS = [ ',', ';', '\t' ];
	const ENCODINGS = [ 'UTF-8', 'Windows-1252' ];
	/** Codici di errore che significano permesso negato: dell'ability e della Abilities API (403). */
	const PERMISSION_CODES = [ 'forbidden', 'rest_ability_cannot_execute', 'ability_invalid_permissions', 'rest_forbidden' ];

	/* ---------- Funzioni pure ---------- */

	/** Vero se un filtro non ha valore: assente, null, stringa vuota o lista vuota. */
	function isEmpty( value ) {
		return value === undefined || value === null || value === '' || ( Array.isArray( value ) && value.length === 0 );
	}

	/** Base64 dei byte. Funziona con array grandi (niente spread su tutto l'array) e in node senza btoa. */
	function toBase64( bytes ) {
		const u8 = bytes instanceof Uint8Array ? bytes : Uint8Array.from( bytes );
		if ( typeof btoa !== 'function' ) {
			return Buffer.from( u8 ).toString( 'base64' );
		}
		let bin = '';
		for ( let i = 0; i < u8.length; i += 0x8000 ) {
			bin += String.fromCharCode.apply( null, u8.subarray( i, i + 0x8000 ) );
		}
		return btoa( bin );
	}

	/**
	 * Pezzi [start, end) di un file di `total` byte, da `size` byte (default LIMITS.chunkBytes).
	 * Sempre almeno un pezzo, anche con total 0: [{ start: 0, end: 0, last: true }]. Solo l'ultimo ha last true.
	 */
	function chunkRanges( total, size = LIMITS.chunkBytes ) {
		const out = [];
		let start = 0;
		do {
			const end = Math.min( start + size, total );
			out.push( { start, end, last: end >= total } );
			start = end;
		} while ( start < total );
		return out;
	}

	/** Colonne di tutti i gruppi, nell'ordine. */
	function flatColumns( groups ) {
		return groups.flatMap( ( g ) => g.columns );
	}

	/** Gruppi con le sole colonne importabili (exportOnly false); i gruppi rimasti vuoti si tolgono. */
	function importGroups( groups ) {
		return groups
			.map( ( g ) => ( { ...g, columns: g.columns.filter( ( c ) => ! c.exportOnly ) } ) )
			.filter( ( g ) => g.columns.length > 0 );
	}

	/**
	 * Chiavi del mapping per ogni intestazione: le intestazioni stesse se tutte non vuote (dopo trim) e uniche,
	 * altrimenti gli indici come stringa ('0', '1', …) per tutte. Il server confronta il testo esatto, senza trim;
	 * un'intestazione di sole cifre diventerebbe un indice in PHP, quindi anche lei porta agli indici.
	 */
	function mappingKeys( headers ) {
		const raw = headers.map( ( h ) => String( h ) );
		const unique = new Set( raw ).size === raw.length;
		const allFilled = raw.every( ( h ) => h.trim() !== '' );
		// PHP converte in indici interi le chiavi JSON numeriche: con un'intestazione tutta di cifre si usano gli indici.
		const numeric = raw.some( ( h ) => /^-?\d+$/.test( h ) );
		return unique && allFilled && ! numeric ? raw : raw.map( ( _, i ) => String( i ) );
	}

	/**
	 * Scelte iniziali da `suggested` (lista posizionale di id o null, allineata a headers).
	 * null, id assente dal catalogo o exportOnly → SKIP; un id già scelto da una colonna precedente → SKIP.
	 */
	function initialChoices( headers, suggested, groups ) {
		const known = new Set( flatColumns( groups ).filter( ( c ) => ! c.exportOnly ).map( ( c ) => c.id ) );
		const used = new Set();
		return headers.map( ( _, i ) => {
			const id = suggested[ i ];
			if ( ! known.has( id ) || used.has( id ) ) {
				return SKIP;
			}
			used.add( id );
			return id;
		} );
	}

	/** Mapping per content-csv-import: mappingKeys(headers)[i] → choices[i], senza le voci SKIP. */
	function toMapping( headers, choices ) {
		const keys = mappingKeys( headers );
		// Senza prototipo: un'intestazione "__proto__" resta una chiave normale.
		const mapping = Object.create( null );
		choices.forEach( ( id, i ) => {
			if ( id !== SKIP ) {
				mapping[ keys[ i ] ] = id;
			}
		} );
		return mapping;
	}

	/**
	 * Problemi che bloccano il passo Mapping:
	 * - duplicates: [{ id, label, headers }] per ogni id scelto da più colonne; headers sono i nomi delle colonne
	 *   del file (intestazione, o `#n` con n = indice + 1 se vuota), nell'ordine del file;
	 * - missing: [{ id, label }] per ogni colonna required e non exportOnly del catalogo non scelta, nell'ordine del catalogo.
	 */
	function mappingProblems( choices, groups, headers ) {
		const cols = flatColumns( groups );
		const labelOf = ( id ) => {
			const c = cols.find( ( col ) => col.id === id );
			return c ? c.label : id;
		};

		const where = new Map();
		choices.forEach( ( id, i ) => {
			if ( id === SKIP ) {
				return;
			}
			if ( ! where.has( id ) ) {
				where.set( id, [] );
			}
			where.get( id ).push( i );
		} );

		const duplicates = [];
		where.forEach( ( idx, id ) => {
			if ( idx.length > 1 ) {
				duplicates.push( {
					id,
					label: labelOf( id ),
					headers: idx.map( ( i ) => String( headers[ i ] ).trim() || `#${ i + 1 }` ),
				} );
			}
		} );

		const chosen = new Set( choices );
		const missing = cols
			.filter( ( c ) => c.required && ! c.exportOnly && ! chosen.has( c.id ) )
			.map( ( c ) => ( { id: c.id, label: c.label } ) );

		return { duplicates, missing };
	}

	/**
	 * Chiavi di confronto possibili, [{ value, label }] con label dal catalogo: 'slug' sempre per prima,
	 * poi 'id' se scelto, poi le colonne 'field:*' scelte con multiple false e fieldType diverso da image, file, gallery
	 * e relation (non sono chiavi di confronto sensate), nell'ordine delle scelte.
	 */
	function keyOptions( choices, groups ) {
		const cols = flatColumns( groups );
		const labelOf = ( id ) => {
			const c = cols.find( ( col ) => col.id === id );
			return c ? c.label : id;
		};
		const out = [ { value: 'slug', label: labelOf( 'slug' ) } ];
		choices.forEach( ( id ) => {
			const c = cols.find( ( col ) => col.id === id );
			const usable = c && ! c.multiple && ! [ 'image', 'file', 'gallery', 'relation' ].includes( c.fieldType );
			if ( id === 'id' || ( usable && id.startsWith( 'field:' ) ) ) {
				out.push( { value: id, label: labelOf( id ) } );
			}
		} );
		return out;
	}

	/** Regole di default, come CsvImportRules. */
	function defaultRules() {
		return { key: 'slug', mode: 'both', empty: 'ignore', newStatus: 'draft', createTerms: false, downloadImages: false };
	}

	/** Opzioni delle celle di default, come CsvCellOptions. */
	function defaultCellOptions() {
		return { separator: '|', decimal: '.', dateFormat: 'Y-m-d', datetimeFormat: 'Y-m-d H:i', timeFormat: 'H:i' };
	}

	/**
	 * Oggetto del file per `wp nucleo csv import --map-file`:
	 * { type, mapping: toMapping(headers, choices), rules, cellOptions, dialect: { delimiter, encoding } }.
	 * `plan` = { type, headers, choices, rules, cellOptions, dialect }; dal dialetto si tengono solo delimiter ed encoding.
	 */
	function mapFile( plan ) {
		return {
			type: plan.type,
			mapping: toMapping( plan.headers, plan.choices ),
			rules: plan.rules,
			cellOptions: plan.cellOptions,
			dialect: { delimiter: plan.dialect.delimiter, encoding: plan.dialect.encoding },
		};
	}

	/** Testo .json di mapFile(plan): JSON con rientro di 2 spazi e a capo finale. */
	function mapFileText( plan ) {
		return JSON.stringify( mapFile( plan ), null, 2 ) + '\n';
	}

	/** { created: 0, updated: 0, unchanged: 0, skipped: 0, failed: 0 }. */
	function emptyCounts() {
		return { created: 0, updated: 0, unchanged: 0, skipped: 0, failed: 0 };
	}

	/** Somma chiave per chiave delle cinque voci; un valore non intero o assente vale 0. */
	function addCounts( a, b ) {
		const intOf = ( v ) => ( Number.isInteger( v ) ? v : 0 );
		const out = {};
		Object.keys( emptyCounts() ).forEach( ( key ) => {
			out[ key ] = intOf( a[ key ] ) + intOf( b[ key ] );
		} );
		return out;
	}

	/** Un valore numerico, come '-5' o '3.5e2': non riceve l'apice contro l'iniezione di formule. */
	const NUMERIC = /^[+-]?(\d+(\.\d*)?|\.\d+)(e[+-]?\d+)?$/i;

	/**
	 * Una riga CSV come CsvCodec::serialize (fputcsv): termina con \r\n; cella tra virgolette se contiene il delimitatore,
	 * ", spazio, \t, \r o \n, con " raddoppiate; una cella non numerica che inizia con = + - @ \t \r prende un ' davanti.
	 */
	function csvLine( cells, delimiter ) {
		const line = cells.map( ( cell ) => {
			let value = cell === null || cell === undefined ? '' : String( cell );
			if ( value !== '' && ! NUMERIC.test( value ) && /^[=+\-@\t\r]/.test( value ) ) {
				value = `'${ value }`;
			}
			const quote = [ delimiter, '"', ' ', '\t', '\r', '\n' ].some( ( ch ) => value.includes( ch ) );
			return quote ? `"${ value.replace( /"/g, '""' ) }"` : value;
		} );
		return line.join( delimiter ) + '\r\n';
	}

	/**
	 * Accumula l'errorsCsv di un blocco. Il nucleo mette l'intestazione solo nel blocco con offset 0:
	 * se `acc` è vuoto, `chunk` non è vuoto e `offset` > 0, prima di chunk si aggiunge csvLine([...headers, 'error'], delimiter).
	 * Restituisce acc + (intestazione) + chunk.
	 */
	function appendErrorsCsv( acc, chunk, offset, headers, delimiter ) {
		const head = ! acc && chunk && offset > 0 ? csvLine( [ ...headers, 'error' ], delimiter ) : '';
		return ( acc || '' ) + head + ( chunk || '' );
	}

	/**
	 * Unisce gli errori di un blocco: { rows, total } con rows le prime `cap` righe (default LIMITS.errorRows)
	 * e total il numero di tutte. `acc` null o undefined = { rows: [], total: 0 }. Non modifica acc.
	 */
	function mergeErrors( acc, errors, cap = LIMITS.errorRows ) {
		const prev = acc || { rows: [], total: 0 };
		return {
			rows: prev.rows.concat( errors ).slice( 0, cap ),
			total: prev.total + errors.length,
		};
	}

	/** Percentuale intera 0–100 di done su total; total <= 0 → 100. */
	function percent( done, total ) {
		if ( total <= 0 ) {
			return 100;
		}
		return Math.min( 100, Math.max( 0, Math.floor( ( done / total ) * 100 ) ) );
	}

	/** Nome del file esportato: nucleo-<type>-AAAA-MM-GG.csv, data locale di `date`. */
	function exportFileName( type, date ) {
		const two = ( n ) => String( n ).padStart( 2, '0' );
		return `nucleo-${ type }-${ date.getFullYear() }-${ two( date.getMonth() + 1 ) }-${ two( date.getDate() ) }.csv`;
	}

	/**
	 * Input di content-csv-export. `req` = { type, columns, filters: { status, terms, dateFrom, dateTo }, options, offset, limit }.
	 * Si tolgono: status vuoto, tassonomie con lista vuota (e terms se resta vuoto), date vuote, filters se resta vuoto.
	 * columns, options, offset e limit passano come sono.
	 */
	function exportInput( req ) {
		const { filters, ...rest } = req;
		const out = { ...rest };
		const source = filters || {};
		const kept = {};
		Object.keys( source ).forEach( ( key ) => {
			const value = source[ key ];
			if ( key === 'terms' ) {
				const terms = {};
				Object.keys( value || {} ).forEach( ( tax ) => {
					if ( ! isEmpty( value[ tax ] ) ) {
						terms[ tax ] = value[ tax ];
					}
				} );
				if ( Object.keys( terms ).length > 0 ) {
					kept.terms = terms;
				}
			} else if ( ! isEmpty( value ) ) {
				kept[ key ] = value;
			}
		} );
		if ( Object.keys( kept ).length > 0 ) {
			out.filters = kept;
		}
		return out;
	}

	/** 'permission' per i PERMISSION_CODES, 'job' per job_not_found, altrimenti 'other'. res = { ok: false, error }. */
	function errorKind( res ) {
		const code = res && res.error && res.error.code;
		if ( PERMISSION_CODES.includes( code ) ) {
			return 'permission';
		}
		if ( code === 'job_not_found' ) {
			return 'job';
		}
		return 'other';
	}

	const api = {
		LIMITS, SKIP, STATUSES, NEW_STATUSES, MODES, DELIMITERS, ENCODINGS, PERMISSION_CODES,
		toBase64, chunkRanges, flatColumns, importGroups, mappingKeys, initialChoices, toMapping, mappingProblems,
		keyOptions, defaultRules, defaultCellOptions, mapFile, mapFileText, emptyCounts, addCounts, csvLine,
		appendErrorsCsv, mergeErrors, percent, exportFileName, exportInput, errorKind,
	};

	/* ---------- Solo nel browser ---------- */

	if ( root.wp && root.wp.element ) {
		const { __ } = ( root.wp && root.wp.i18n ) || { __: ( text ) => text };

		/** Scarica `text` come file `name` (Blob con `mime`, default 'text/csv;charset=utf-8'). */
		function downloadText( text, name, mime ) {
			const url = root.URL.createObjectURL( new root.Blob( [ text ], { type: mime || 'text/csv;charset=utf-8' } ) );
			const a = root.document.createElement( 'a' );
			a.href = url;
			a.download = name;
			root.document.body.appendChild( a );
			a.click();
			a.remove();
			setTimeout( () => root.URL.revokeObjectURL( url ), 1000 );
		}

		/**
		 * Messaggio per l'utente di una risposta { ok: false, error }. Permesso negato: spiega che servono la capability
		 * `import` (action 'import') o `export` (action 'export') di WordPress. Altrimenti error.message, o un testo generico.
		 */
		function errorText( res, action ) {
			const kind = errorKind( res );
			if ( kind === 'permission' ) {
				return action === 'import'
					? __( 'You need the WordPress "import" capability to import content. Ask an administrator.', 'nucleo' )
					: __( 'You need the WordPress "export" capability to export content. Ask an administrator.', 'nucleo' );
			}
			if ( kind === 'job' ) {
				return __( 'The uploaded file is no longer available. Choose it again.', 'nucleo' );
			}
			return ( res && res.error && res.error.message ) || __( 'The operation failed.', 'nucleo' );
		}

		Object.assign( api, { downloadText, errorText } );
		root.nucleoToolsCsv = Object.assign( root.nucleoToolsCsv || {}, api );
	}

	if ( typeof module === 'object' && module.exports ) {
		module.exports = api;
	}
} )();
