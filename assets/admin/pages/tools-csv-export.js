/**
 * Strumenti, scheda CSV: card "Esporta in CSV" (ExportCard) dell'export CSV dei contenuti (ability nucleo/content-csv-*).
 * Nessun build: wp.element, wp.i18n. Dipende da ui.js (window.nucleoUI) e da tools-csv.js (window.nucleoToolsCsv).
 * Nel browser è window.nucleoToolsCsv.ExportCard.
 */
( function () {
	'use strict';

	const root = typeof window !== 'undefined' ? window : {};

	const { __ } = ( root.wp && root.wp.i18n ) || { __: ( text ) => text };

	/** Filtri vuoti: nessuno stato, nessun termine, nessuna data. */
	function emptyFilters() {
		return { status: [], terms: {}, dateFrom: '', dateTo: '' };
	}

	/** `list` con gli `ids` aggiunti (on) o tolti (non on). */
	function withIds( list, ids, on ) {
		if ( on ) {
			return list.concat( ids.filter( ( id ) => ! list.includes( id ) ) );
		}
		return list.filter( ( id ) => ! ids.includes( id ) );
	}

	const el = root.wp && root.wp.element;
	if ( el && root.nucleoUI ) {
		const { createElement: h, useState, useEffect, useRef } = el;
		const UI = root.nucleoUI;

		const STATUS_LABELS = {
			publish: __( 'Published', 'nucleo' ),
			draft: __( 'Draft', 'nucleo' ),
			pending: __( 'Pending review', 'nucleo' ),
			private: __( 'Private', 'nucleo' ),
			future: __( 'Scheduled', 'nucleo' ),
		};
		const DELIMITER_OPTIONS = [
			{ value: ',', label: __( 'Comma', 'nucleo' ) },
			{ value: ';', label: __( 'Semicolon', 'nucleo' ) },
			{ value: '\t', label: __( 'Tab', 'nucleo' ) },
		];
		const HEADER_OPTIONS = [
			{ value: 'label', label: __( 'Labels', 'nucleo' ) },
			{ value: 'id', label: __( 'Column ids', 'nucleo' ) },
		];

		function CheckField( { label, checked, onChange } ) {
			return h( 'label', { className: 'nc-check' },
				h( 'input', { type: 'checkbox', checked: Boolean( checked ), onChange: ( e ) => onChange( e.target.checked ) } ),
				' ',
				label );
		}

		function SelectField( { label, value, options, onChange } ) {
			return h( 'label', { className: 'nc-field' },
				h( 'span', null, label ),
				h( 'select', { className: 'nc-select', value, onChange: ( e ) => onChange( e.target.value ) },
					options.map( ( o ) => h( 'option', { key: o.value, value: o.value }, o.label ) ) ) );
		}

		/** Selezione multipla di termini: `value` è la lista degli slug scelti. */
		function TermField( { label, options, value, onChange } ) {
			return h( 'label', { className: 'nc-field' },
				h( 'span', null, label ),
				h( 'select', {
					className: 'nc-select',
					multiple: true,
					value,
					onChange: ( e ) => onChange( Array.from( e.target.options ).filter( ( o ) => o.selected ).map( ( o ) => o.value ) ),
				}, options.map( ( t ) => h( 'option', { key: t.slug, value: t.slug }, t.name ) ) ) );
		}

		function ExportCard() {
			const lib = root.nucleoToolsCsv;
			const [ types, setTypes ] = useState( null );
			const [ type, setType ] = useState( '' );
			const [ groups, setGroups ] = useState( null );
			const [ selected, setSelected ] = useState( [] );
			const [ terms, setTerms ] = useState( {} );
			const [ filters, setFilters ] = useState( emptyFilters );
			const [ format, setFormat ] = useState( { delimiter: ',', header: 'label', bom: true } );
			const [ count, setCount ] = useState( null );
			const [ countNote, setCountNote ] = useState( null );
			const [ note, setNote ] = useState( null );
			const [ running, setRunning ] = useState( false );
			const [ progress, setProgress ] = useState( 0 );
			const loadSeq = useRef( 0 );
			const countSeq = useRef( 0 );

			const columns = groups ? lib.flatColumns( groups ) : [];
			const taxColumns = columns.filter( ( c ) => c.id.indexOf( 'tax:' ) === 0 );
			// Colonne scelte, nell'ordine del catalogo.
			const ordered = columns.map( ( c ) => c.id ).filter( ( id ) => selected.includes( id ) );
			const colKey = ordered.join( '|' );
			const filterKey = JSON.stringify( filters );
			const exportOpts = { delimiter: format.delimiter, header: format.header, bom: format.bom };

			// Tipi di contenuto, al caricamento.
			useEffect( () => {
				let alive = true;
				UI.call( 'nucleo/content-list', { perPage: 1 } ).then( ( res ) => {
					if ( ! alive ) {
						return;
					}
					if ( ! res || ! res.ok ) {
						setNote( { tone: 'err', text: lib.errorText( res, 'export' ) } );
						return;
					}
					const list = res.types || [];
					setTypes( list );
					setType( list.length ? list[ 0 ].type : '' );
				} );
				return () => {
					alive = false;
				};
			}, [] );

			// Colonne e termini del tipo scelto; ogni risposta vecchia viene ignorata.
			useEffect( () => {
				if ( ! type ) {
					return;
				}
				const seq = ++loadSeq.current;
				setGroups( null );
				setSelected( [] );
				setTerms( {} );
				setFilters( emptyFilters() );
				setNote( null );
				UI.call( 'nucleo/content-csv-columns', { type } ).then( ( res ) => {
					if ( seq !== loadSeq.current ) {
						return;
					}
					if ( ! res || ! res.ok ) {
						setGroups( [] );
						setNote( { tone: 'err', text: lib.errorText( res, 'export' ) } );
						return;
					}
					const list = res.groups || [];
					setGroups( list );
					setSelected( lib.flatColumns( list ).map( ( c ) => c.id ) );
					lib.flatColumns( list ).forEach( ( c ) => {
						if ( c.id.indexOf( 'tax:' ) !== 0 ) {
							return;
						}
						const slug = c.id.slice( 4 );
						UI.call( 'nucleo/terms-get', { taxonomy: slug } ).then( ( r ) => {
							// Una tassonomia in errore resta senza filtro.
							if ( seq !== loadSeq.current || ! r || ! r.ok ) {
								return;
							}
							setTerms( ( prev ) => Object.assign( {}, prev, { [ slug ]: r.terms || [] } ) );
						} );
					} );
				} );
			}, [ type ] );

			// Conteggio degli elementi, con ritardo; una risposta vecchia viene ignorata.
			useEffect( () => {
				const seq = ++countSeq.current;
				setCount( null );
				setCountNote( null );
				if ( ! type || ordered.length === 0 ) {
					return undefined;
				}
				const timer = setTimeout( () => {
					UI.call( 'nucleo/content-csv-export', lib.exportInput( {
						type, columns: ordered, filters, options: exportOpts, offset: 0, limit: 1,
					} ) ).then( ( res ) => {
						if ( seq !== countSeq.current ) {
							return;
						}
						if ( res && res.ok ) {
							setCount( res.total );
						} else {
							setCountNote( { tone: 'err', text: lib.errorText( res, 'export' ) } );
						}
					} );
				}, 400 );
				return () => clearTimeout( timer );
			}, [ type, colKey, filterKey ] );

			/** Scarica tutti i blocchi dell'export e poi il file. */
			const onDownload = () => {
				if ( running || ordered.length === 0 ) {
					return;
				}
				const chunks = [];
				const base = { type, columns: ordered, filters, options: exportOpts };
				setRunning( true );
				setNote( null );
				setProgress( 0 );
				const step = ( offset ) => UI.call( 'nucleo/content-csv-export', lib.exportInput(
					Object.assign( {}, base, { offset, limit: lib.LIMITS.exportLimit } ) ) ).then( ( res ) => {
					if ( ! res || ! res.ok ) {
						setNote( { tone: 'err', text: lib.errorText( res, 'export' ) } );
						return null;
					}
					chunks.push( res.text || '' );
					if ( res.next === null || res.next === undefined ) {
						return chunks.join( '' );
					}
					setProgress( lib.percent( res.next, Number( res.total ) || 0 ) );
					return step( res.next );
				} );
				step( 0 )
					.then( ( text ) => {
						if ( typeof text === 'string' ) {
							lib.downloadText( text, lib.exportFileName( type, new Date() ) );
						}
					} )
					.finally( () => {
						setRunning( false );
					} );
			};

			const allIds = columns.map( ( c ) => c.id );

			const columnsFieldset = h( 'fieldset', { className: 'nc-fieldset' },
				h( 'legend', null, __( 'Columns', 'nucleo' ) ),
				h( 'div', { className: 'nc-row' },
					h( 'button', {
						type: 'button',
						className: 'nc-btn nc-btn--secondary',
						'aria-label': __( 'Select all columns', 'nucleo' ),
						onClick: () => setSelected( withIds( selected, allIds, true ) ),
					}, __( 'Select all', 'nucleo' ) ),
					' ',
					h( 'button', {
						type: 'button',
						className: 'nc-btn nc-btn--secondary',
						'aria-label': __( 'Clear all columns', 'nucleo' ),
						onClick: () => setSelected( withIds( selected, allIds, false ) ),
					}, __( 'Clear', 'nucleo' ) ) ),
				groups === null
					? h( UI.Skeleton, { lines: 3 } )
					: groups.map( ( g, i ) => {
						const ids = g.columns.map( ( c ) => c.id );
						return h( 'fieldset', { key: i, className: 'nc-fieldset' },
							h( 'legend', null, g.label ),
							h( 'div', { className: 'nc-row' },
								h( 'button', {
									type: 'button',
									className: 'nc-btn nc-btn--secondary',
									'aria-label': root.wp.i18n.sprintf( __( 'Select all in %s', 'nucleo' ), g.label ),
									onClick: () => setSelected( withIds( selected, ids, true ) ),
								}, __( 'Select all', 'nucleo' ) ),
								' ',
								h( 'button', {
									type: 'button',
									className: 'nc-btn nc-btn--secondary',
									'aria-label': root.wp.i18n.sprintf( __( 'Clear %s', 'nucleo' ), g.label ),
									onClick: () => setSelected( withIds( selected, ids, false ) ),
								}, __( 'Clear', 'nucleo' ) ) ),
							g.columns.map( ( c ) => h( CheckField, {
								key: c.id,
								label: c.label,
								checked: selected.includes( c.id ),
								onChange: ( on ) => setSelected( withIds( selected, [ c.id ], on ) ),
							} ) ) );
					} ) );

			const body = h( 'div', { className: 'nc-stack' },
				note && h( UI.Notice, { tone: note.tone }, note.text ),
				h( SelectField, {
					label: __( 'Content type', 'nucleo' ),
					value: type,
					options: ( types || [] ).map( ( t ) => ( { value: t.type, label: t.label } ) ),
					onChange: setType,
				} ),
				columnsFieldset,
				h( 'fieldset', { className: 'nc-fieldset' },
					h( 'legend', null, __( 'Status', 'nucleo' ) ),
					lib.STATUSES.map( ( s ) => h( CheckField, {
						key: s,
						label: STATUS_LABELS[ s ] || s,
						checked: filters.status.includes( s ),
						onChange: ( on ) => setFilters( Object.assign( {}, filters, { status: withIds( filters.status, [ s ], on ) } ) ),
					} ) ),
					h( 'p', { className: 'nc-field__help' },
						__( 'With no status selected, all items but trash are exported.', 'nucleo' ) ) ),
				taxColumns.filter( ( c ) => terms[ c.id.slice( 4 ) ] ).map( ( c ) => {
					const slug = c.id.slice( 4 );
					return h( TermField, {
						key: c.id,
						label: c.label,
						options: terms[ slug ],
						value: filters.terms[ slug ] || [],
						onChange: ( vals ) => setFilters( Object.assign( {}, filters, {
							terms: Object.assign( {}, filters.terms, { [ slug ]: vals } ),
						} ) ),
					} );
				} ),
				h( 'label', { className: 'nc-field' },
					h( 'span', null, __( 'Date from', 'nucleo' ) ),
					h( 'input', {
						className: 'nc-input',
						type: 'date',
						value: filters.dateFrom,
						onChange: ( e ) => setFilters( Object.assign( {}, filters, { dateFrom: e.target.value } ) ),
					} ) ),
				h( 'label', { className: 'nc-field' },
					h( 'span', null, __( 'Date to', 'nucleo' ) ),
					h( 'input', {
						className: 'nc-input',
						type: 'date',
						value: filters.dateTo,
						onChange: ( e ) => setFilters( Object.assign( {}, filters, { dateTo: e.target.value } ) ),
					} ) ),
				h( SelectField, {
					label: __( 'Delimiter', 'nucleo' ),
					value: format.delimiter,
					options: DELIMITER_OPTIONS,
					onChange: ( v ) => setFormat( Object.assign( {}, format, { delimiter: v } ) ),
				} ),
				h( SelectField, {
					label: __( 'Header', 'nucleo' ),
					value: format.header,
					options: HEADER_OPTIONS,
					onChange: ( v ) => setFormat( Object.assign( {}, format, { header: v } ) ),
				} ),
				h( CheckField, {
					label: __( 'Add BOM (for Excel)', 'nucleo' ),
					checked: format.bom,
					onChange: ( on ) => setFormat( Object.assign( {}, format, { bom: on } ) ),
				} ) );

			const foot = h( 'div', null,
				countNote && h( UI.Notice, { tone: countNote.tone }, countNote.text ),
				count !== null && h( 'p', { className: 'nc-muted', 'aria-live': 'polite' },
					/* translators: %d: number of items that will be exported. */
					root.wp.i18n.sprintf( __( '%d items will be exported.', 'nucleo' ), count ) ),
				running && h( UI.Progress, { value: progress, label: __( 'Export progress', 'nucleo' ) } ),
				running && h( 'p', { className: 'nc-muted', 'aria-live': 'polite' },
					/* translators: %d: export progress as a percentage. */
					root.wp.i18n.sprintf( __( 'Exporting… %d%%', 'nucleo' ), progress ) ),
				h( 'button', {
					type: 'button',
					className: 'nc-btn nc-btn--primary',
					disabled: running || ordered.length === 0,
					'aria-busy': running ? 'true' : undefined,
					onClick: onDownload,
				}, __( 'Download CSV', 'nucleo' ) ) );

			return h( UI.Card, { title: __( 'Export to CSV', 'nucleo' ), foot }, body );
		}

		root.nucleoToolsCsv = root.nucleoToolsCsv || {};
		root.nucleoToolsCsv.ExportCard = ExportCard;
	}
} )();
