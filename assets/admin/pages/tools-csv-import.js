/**
 * Strumenti, scheda CSV: procedura guidata di import dei contenuti (ability nucleo/content-csv-*).
 * Nessun build: wp.element, wp.i18n. Dipende da ui.js (window.nucleoUI) e da tools-csv.js (window.nucleoToolsCsv),
 * le cui funzioni pure si leggono al momento del render.
 */
( function () {
	'use strict';

	const root = typeof window !== 'undefined' ? window : {};

	const el = root.wp && root.wp.element;
	if ( el && root.nucleoUI ) {
		const { createElement: h, useState, useEffect, useRef } = el;
		const { __, sprintf } = root.wp.i18n;

		/** Testo di una cella per l'anteprima: vuoto per null o undefined. */
		function cellText( value ) {
			return value === undefined || value === null ? '' : String( value );
		}

		/** Etichetta di uno stato per il menu "Status of new items". */
		function statusLabel( status ) {
			const labels = {
				draft: __( 'Draft', 'nucleo' ),
				pending: __( 'Pending review', 'nucleo' ),
				publish: __( 'Published', 'nucleo' ),
				private: __( 'Private', 'nucleo' ),
			};
			return labels[ status ] || status;
		}

		/** Campo con etichetta, controllo e aiuto opzionale (stessa struttura di content.js). */
		function field( label, control, help ) {
			return h( 'label', { className: 'nc-field' },
				h( 'span', null, label ),
				control,
				help && h( 'span', { className: 'nc-field__help' }, help ) );
		}

		/** Casella di controllo con etichetta. */
		function check( label, checked, onChange ) {
			return h( 'label', { className: 'nc-check' },
				h( 'input', { type: 'checkbox', checked, onChange: ( e ) => onChange( e.target.checked ) } ),
				h( 'span', null, label ) );
		}

		/** Gruppo di pulsanti radio con legenda. options = [{ value, label }]. */
		function radios( name, legend, value, options, onChange ) {
			return h( 'fieldset', { className: 'nc-fieldset' },
				h( 'legend', null, legend ),
				options.map( ( o ) => h( 'label', { key: o.value, className: 'nc-check' },
					h( 'input', { type: 'radio', name, value: o.value, checked: value === o.value, onChange: () => onChange( o.value ) } ),
					h( 'span', null, o.label ) ) ) );
		}

		/** Procedura guidata di import CSV: File, Mapping, Rules, Preview, Import. */
		function ImportWizard() {
			const T = root.nucleoToolsCsv;
			const UI = root.nucleoUI;
			const { Card, Notice, Table, Confirm } = UI;

			const [ step, setStep ] = useState( 1 );
			const [ types, setTypes ] = useState( [] );
			const [ type, setType ] = useState( '' );
			const [ fileKey, setFileKey ] = useState( 0 );
			const [ fileError, setFileError ] = useState( null );
			const [ upload, setUpload ] = useState( null ); // { sent, total }
			const [ busy, setBusy ] = useState( false );
			const [ job, setJob ] = useState( null ); // { jobId, headers, sample, rows, dialect }
			const [ fileName, setFileName ] = useState( '' );
			const [ catalog, setCatalog ] = useState( null ); // { type, groups }
			const [ choices, setChoices ] = useState( [] );
			const [ rules, setRules ] = useState( T.defaultRules() );
			const [ cellOptions, setCellOptions ] = useState( T.defaultCellOptions() );
			const [ run, setRun ] = useState( null ); // { mode, running, finished, stopped, counts, errors, errorsCsv, progress, line, error }
			const [ notice, setNotice ] = useState( null ); // { tone, text }
			const [ confirmOpen, setConfirmOpen ] = useState( false );
			const stopRef = useRef( false );

			const groups = catalog && catalog.type === type ? catalog.groups : [];
			const headers = job ? job.headers : [];
			const keyOpts = T.keyOptions( choices, groups );
			const keyValue = keyOpts.some( ( o ) => o.value === rules.key ) ? rules.key : 'slug';
			const effRules = { ...rules, key: keyValue };
			const problems = job ? T.mappingProblems( choices, groups, headers ) : { duplicates: [], missing: [] };
			const problemCount = problems.duplicates.length + problems.missing.length;
			const cellValid = [ cellOptions.separator, cellOptions.dateFormat, cellOptions.datetimeFormat, cellOptions.timeFormat ]
				.every( ( v ) => v.trim() !== '' );
			const running = !! ( run && run.running );
			const importStarted = !! ( run && run.mode === 'import' );

			useEffect( () => {
				let alive = true;
				UI.call( 'nucleo/content-list', { perPage: 1 } ).then( ( res ) => {
					if ( ! alive ) {
						return;
					}
					if ( res && res.ok ) {
						setTypes( res.types || [] );
					} else {
						setNotice( { tone: 'err', text: T.errorText( res, 'import' ) } );
					}
				} );
				return () => {
					alive = false;
				};
			}, [] );

			useEffect( () => {
				if ( step === 4 ) {
					startRun( true );
				}
			}, [ step ] );

			useEffect( () => () => {
				stopRef.current = true;
			}, [] );

			/** Svuota il file, il job e tutto ciò che ne dipende. Il tipo resta. */
			function clearJob() {
				setJob( null );
				setFileName( '' );
				setChoices( [] );
				setRun( null );
				setConfirmOpen( false );
				setUpload( null );
				setFileKey( ( k ) => k + 1 );
				setRules( T.defaultRules() );
				setCellOptions( T.defaultCellOptions() );
			}

			/** Torna al passo 1 con un avviso, job cancellato. */
			function backToStart( text ) {
				clearJob();
				setStep( 1 );
				setNotice( { tone: 'warn', text } );
			}

			/** Mostra l'errore di una risposta; se il job non esiste più, torna al passo 1. */
			function failed( res ) {
				if ( T.errorKind( res ) === 'job' ) {
					backToStart( T.errorText( res, 'import' ) );
					return;
				}
				setNotice( { tone: 'err', text: T.errorText( res, 'import' ) } );
			}

			function onType( value ) {
				setType( value );
				setFileError( null );
				setNotice( null );
				clearJob();
			}

			async function onFile( file ) {
				setFileError( null );
				setNotice( null );
				clearJob();
				if ( ! file ) {
					return;
				}
				if ( file.size > T.LIMITS.maxBytes ) {
					setFileError( sprintf(
						/* translators: %d: maximum file size in megabytes */
						__( 'The file is larger than the %d MB limit.', 'nucleo' ),
						Math.round( T.LIMITS.maxBytes / 1048576 ) ) );
					return;
				}

				setBusy( true );
				setUpload( { sent: 0, total: file.size } );
				let list = catalog && catalog.type === type ? catalog.groups : null;
				if ( ! list ) {
					const cols = await UI.call( 'nucleo/content-csv-columns', { type } );
					if ( ! cols || ! cols.ok ) {
						setBusy( false );
						setUpload( null );
						failed( cols );
						return;
					}
					list = cols.groups;
					setCatalog( { type, groups: list } );
				}

				let res = null;
				let jobId = null;
				for ( const piece of T.chunkRanges( file.size, T.LIMITS.chunkBytes ) ) {
					const bytes = new Uint8Array( await file.slice( piece.start, piece.end ).arrayBuffer() );
					const input = { type, data: T.toBase64( bytes ), done: piece.last };
					if ( jobId === null ) {
						input.name = file.name;
					} else {
						input.jobId = jobId;
					}
					res = await UI.call( 'nucleo/content-csv-open', input );
					if ( ! res || ! res.ok ) {
						break;
					}
					jobId = res.jobId;
					setUpload( { sent: piece.end, total: file.size } );
				}
				setBusy( false );
				setUpload( null );
				if ( ! res || ! res.ok ) {
					failed( res );
					return;
				}
				setFileName( file.name );
				setJob( { jobId: res.jobId, headers: res.headers, sample: res.sample, rows: res.rows, dialect: res.dialect } );
				setChoices( T.initialChoices( res.headers, res.suggested, list ) );
			}

			async function changeDialect( delimiter, encoding ) {
				setBusy( true );
				setNotice( null );
				const res = await UI.call( 'nucleo/content-csv-open', {
					type,
					jobId: job.jobId,
					data: '',
					done: true,
					dialect: { delimiter, encoding },
				} );
				setBusy( false );
				if ( ! res || ! res.ok ) {
					failed( res );
					return;
				}
				setJob( { jobId: res.jobId, headers: res.headers, sample: res.sample, rows: res.rows, dialect: res.dialect } );
				setChoices( T.initialChoices( res.headers, res.suggested, groups ) );
			}

			/** Esegue il ciclo di content-csv-import a blocchi: dryRun per l'anteprima, altrimenti scrive davvero. */
			async function startRun( dryRun ) {
				const dialect = job.dialect;
				const rowsTotal = job.rows;
				const mapping = T.toMapping( job.headers, choices );
				const mode = dryRun ? 'preview' : 'import';
				let offset = 0;
				let line = 2;
				let state = {
					mode,
					running: true,
					finished: false,
					stopped: false,
					counts: T.emptyCounts(),
					errors: { rows: [], total: 0 },
					errorsCsv: '',
					progress: 0,
					line,
					error: null,
				};
				stopRef.current = false;
				setRun( state );

				for ( ;; ) {
					const res = await UI.call( 'nucleo/content-csv-import', {
						type,
						jobId: job.jobId,
						mapping,
						rules: effRules,
						cellOptions,
						dialect: { delimiter: dialect.delimiter, encoding: dialect.encoding },
						dryRun,
						offset,
						line,
						limit: T.LIMITS.importLimit,
					} );
					if ( ! res || ! res.ok ) {
						if ( T.errorKind( res ) === 'job' ) {
							backToStart( T.errorText( res, 'import' ) );
						} else {
							setRun( { ...state, running: false, error: T.errorText( res, 'import' ) } );
						}
						return;
					}

					const done = res.next === null || res.next === undefined;
					state = {
						...state,
						counts: T.addCounts( state.counts, res.counts ),
						errors: T.mergeErrors( state.errors, res.errors || [] ),
						errorsCsv: T.appendErrorsCsv( state.errorsCsv, res.errorsCsv, offset, job.headers, dialect.delimiter ),
						progress: T.percent( done ? rowsTotal : res.next, rowsTotal ),
						line: done ? line : res.nextLine,
					};
					if ( done ) {
						setRun( { ...state, running: false, finished: true } );
						return;
					}
					offset = res.next;
					line = res.nextLine;
					if ( stopRef.current ) {
						setRun( { ...state, running: false, finished: true, stopped: true } );
						return;
					}
					setRun( { ...state } );
				}
			}

			function downloadSettings() {
				root.nucleoToolsCsv.downloadText(
					T.mapFileText( { type, headers, choices, rules: effRules, cellOptions, dialect: job.dialect } ),
					`nucleo-${ type }-map.json`,
					'application/json'
				);
			}

			/** Risultati di anteprima o di import: contatori, errori, avanzamento e download. */
			function renderResults() {
				if ( ! run ) {
					return null;
				}
				const counts = [
					[ __( 'Created', 'nucleo' ), run.counts.created ],
					[ __( 'Updated', 'nucleo' ), run.counts.updated ],
					[ __( 'Unchanged', 'nucleo' ), run.counts.unchanged ],
					[ __( 'Skipped', 'nucleo' ), run.counts.skipped ],
					[ __( 'Failed', 'nucleo' ), run.counts.failed ],
				];
				let status = '';
				if ( run.running ) {
					status = sprintf(
						/* translators: %d: percentage of rows processed */
						__( '%d%% done.', 'nucleo' ), run.progress );
				} else if ( run.stopped ) {
					status = sprintf(
						/* translators: %d: line where the import stopped */
						__( 'Stopped at line %d.', 'nucleo' ), run.line );
				} else if ( run.finished ) {
					status = run.mode === 'preview' ? __( 'Preview results', 'nucleo' ) : __( 'Done.', 'nucleo' );
				}
				const errorRows = run.errors.rows;
				return h( 'div', { className: 'nc-stack' },
					run.error && h( Notice, { tone: 'err' }, run.error ),
					h( 'p', { 'aria-live': 'polite' }, status ),
					h( 'ul', { className: 'nc-counts' },
						counts.map( ( [ label, n ] ) => h( 'li', { key: label },
							sprintf(
								/* translators: 1: result label, 2: number of rows */
								__( '%1$s: %2$d', 'nucleo' ), label, n ) ) ) ),
					run.errors.total > 0 && h( Table, {
						columns: [
							{ key: 'line', label: __( 'Line', 'nucleo' ) },
							{ key: 'column', label: __( 'Column', 'nucleo' ), render: ( v ) => v || '—' },
							{ key: 'message', label: __( 'Message', 'nucleo' ) },
						],
						rows: errorRows,
						rowKey: ( r, i ) => i,
					} ),
					run.errors.total > errorRows.length && h( Notice, { tone: 'info' },
						sprintf(
							/* translators: 1: number of errors shown, 2: total number of errors */
							__( 'Showing the first %1$d of %2$d errors. Download the errors file for all of them.', 'nucleo' ),
							errorRows.length, run.errors.total ) ),
					run.errorsCsv && h( 'div', { className: 'nc-actions' },
						h( 'button', {
							type: 'button',
							className: 'nc-btn nc-btn--secondary',
							onClick: () => T.downloadText( '﻿' + run.errorsCsv, `nucleo-${ type }-errors.csv` ),
						}, __( 'Download errors (.csv)', 'nucleo' ) ) ) );
			}

			/** Passo 1: tipo, file, progressi di caricamento e opzioni del dialetto. */
			function renderFile() {
				const maxMb = Math.round( T.LIMITS.maxBytes / 1048576 );
				return h( 'div', { className: 'nc-stack' },
					field( __( 'Content type', 'nucleo' ),
						h( 'select', { className: 'nc-select', value: type, disabled: busy || running, onChange: ( e ) => onType( e.target.value ) },
							h( 'option', { value: '' }, __( 'Choose a content type…', 'nucleo' ) ),
							types.map( ( t ) => h( 'option', { key: t.type, value: t.type }, t.label ) ) ) ),
					field( __( 'CSV file', 'nucleo' ),
						h( 'input', {
							key: fileKey,
							type: 'file',
							className: 'nc-input',
							accept: '.csv,text/csv',
							disabled: ! type || busy,
							onChange: ( e ) => onFile( e.target.files && e.target.files[ 0 ] ),
						} ),
						sprintf(
							/* translators: %d: maximum file size in megabytes */
							__( 'Up to %d MB.', 'nucleo' ), maxMb ) ),
					fileError && h( Notice, { tone: 'err' }, fileError ),
					h( 'p', { 'aria-live': 'polite' },
						upload ? sprintf(
							/* translators: %d: percentage of the file sent */
							__( '%d%% sent.', 'nucleo' ), T.percent( upload.sent, upload.total ) ) : '' ),
					job && h( 'div', null,
						h( 'p', null, sprintf(
							/* translators: %d: number of data rows in the file */
							__( 'Rows found: %d.', 'nucleo' ), job.rows ) ),
						h( 'p', null, sprintf(
							/* translators: %s: name of the uploaded file */
							__( 'File: %s', 'nucleo' ), fileName ) ),
						field( __( 'Delimiter', 'nucleo' ),
							h( 'select', {
								className: 'nc-select',
								value: job.dialect.delimiter,
								disabled: busy,
								onChange: ( e ) => changeDialect( e.target.value, job.dialect.encoding ),
							},
							h( 'option', { value: ',' }, __( 'Comma', 'nucleo' ) ),
							h( 'option', { value: ';' }, __( 'Semicolon', 'nucleo' ) ),
							h( 'option', { value: '\t' }, __( 'Tab', 'nucleo' ) ) ) ),
						field( __( 'Encoding', 'nucleo' ),
							h( 'select', {
								className: 'nc-select',
								value: job.dialect.encoding,
								disabled: busy,
								onChange: ( e ) => changeDialect( job.dialect.delimiter, e.target.value ),
							},
							T.ENCODINGS.map( ( enc ) => h( 'option', { key: enc, value: enc }, enc ) ) ) ) ) );
			}

			/** Passo 2: una riga per intestazione, con esempi e la scelta della colonna. */
			function renderMapping() {
				const rows = headers.map( ( header, i ) => {
					const text = cellText( header ).trim() !== '' ? cellText( header ) : sprintf(
						/* translators: %d: position of an unnamed column */
						__( '#%d', 'nucleo' ), i + 1 );
					const samples = job.sample.slice( 0, 3 ).map( ( r ) => cellText( r[ i ] ) ).filter( ( v ) => v !== '' ).join( ', ' );
					return { key: i, name: text, empty: cellText( header ).trim() === '', samples, choice: choices[ i ], index: i };
				} );
				const problemItems = [
					...problems.duplicates.map( ( d ) => sprintf(
						/* translators: 1: column name in the catalogue, 2: list of columns of the file */
						__( '%1$s is chosen for more than one column: %2$s', 'nucleo' ), d.label, d.headers.join( ', ' ) ) ),
					...problems.missing.map( ( m ) => sprintf(
						/* translators: %s: name of a required column */
						__( 'Required column not mapped: %s', 'nucleo' ), m.label ) ),
				];
				return h( 'div', { className: 'nc-stack' },
					h( Table, {
						columns: [
							{ key: 'name', label: __( 'Column', 'nucleo' ), render: ( v, row ) => row.empty ? h( 'span', { className: 'nc-muted' }, v ) : v },
							{ key: 'samples', label: __( 'Sample values', 'nucleo' ) },
							{ key: 'choice', label: __( 'Import as', 'nucleo' ), render: ( v, row ) => h( 'select', {
								className: 'nc-select',
								'aria-label': row.name,
								value: v,
								onChange: ( e ) => {
									const next = e.target.value;
									setChoices( ( prev ) => prev.map( ( c, j ) => ( j === row.index ? next : c ) ) );
								},
							},
							h( 'option', { value: T.SKIP }, __( 'Do not import', 'nucleo' ) ),
							T.importGroups( groups ).map( ( g ) => h( 'optgroup', { key: g.label, label: g.label },
								g.columns.map( ( c ) => h( 'option', { key: c.id, value: c.id }, c.label ) ) ) ) ) },
						],
						rows,
					} ),
					problemItems.length > 0 && h( Notice, { tone: 'err' },
						h( 'ul', null, problemItems.map( ( text, i ) => h( 'li', { key: i }, text ) ) ) ) );
			}

			/** Passo 3: chiave, modalità, celle vuote, stato dei nuovi elementi e opzioni delle celle. */
			function renderRules() {
				const modes = [
					{ value: 'create', label: __( 'Create new items only', 'nucleo' ) },
					{ value: 'update', label: __( 'Update existing items only', 'nucleo' ) },
					{ value: 'both', label: __( 'Create and update', 'nucleo' ) },
				];
				const setRule = ( key, value ) => setRules( ( prev ) => ( { ...prev, [ key ]: value } ) );
				const setCell = ( key, value ) => setCellOptions( ( prev ) => ( { ...prev, [ key ]: value } ) );
				return h( 'div', { className: 'nc-stack' },
					field( __( 'Match key', 'nucleo' ),
						h( 'select', { className: 'nc-select', value: keyValue, onChange: ( e ) => setRule( 'key', e.target.value ) },
							keyOpts.map( ( o ) => h( 'option', { key: o.value, value: o.value }, o.label ) ) ),
						__( 'Used to find existing items.', 'nucleo' ) ),
					radios( 'nucleo-csv-mode', __( 'Mode', 'nucleo' ), rules.mode, modes, ( v ) => setRule( 'mode', v ) ),
					field( __( 'Empty cells', 'nucleo' ),
						h( 'select', { className: 'nc-select', value: rules.empty, onChange: ( e ) => setRule( 'empty', e.target.value ) },
							h( 'option', { value: 'ignore' }, __( 'Keep the current value', 'nucleo' ) ),
							h( 'option', { value: 'clear' }, __( 'Clear the value', 'nucleo' ) ) ) ),
					field( __( 'Status of new items', 'nucleo' ),
						h( 'select', { className: 'nc-select', value: rules.newStatus, onChange: ( e ) => setRule( 'newStatus', e.target.value ) },
							T.NEW_STATUSES.map( ( s ) => h( 'option', { key: s, value: s }, statusLabel( s ) ) ) ) ),
					check( __( 'Create missing terms', 'nucleo' ), rules.createTerms, ( v ) => setRule( 'createTerms', v ) ),
					check( __( 'Download images from URLs', 'nucleo' ), rules.downloadImages, ( v ) => setRule( 'downloadImages', v ) ),
					field( __( 'Separator of multiple values', 'nucleo' ),
						h( 'input', { className: 'nc-input', type: 'text', value: cellOptions.separator, onChange: ( e ) => setCell( 'separator', e.target.value ) } ) ),
					field( __( 'Decimal mark', 'nucleo' ),
						h( 'select', { className: 'nc-select', value: cellOptions.decimal, onChange: ( e ) => setCell( 'decimal', e.target.value ) },
							h( 'option', { value: '.' }, __( 'Dot (.)', 'nucleo' ) ),
							h( 'option', { value: ',' }, __( 'Comma (,)', 'nucleo' ) ) ) ),
					field( __( 'Date format', 'nucleo' ),
						h( 'input', { className: 'nc-input', type: 'text', value: cellOptions.dateFormat, onChange: ( e ) => setCell( 'dateFormat', e.target.value ) } ) ),
					field( __( 'Date and time format', 'nucleo' ),
						h( 'input', { className: 'nc-input', type: 'text', value: cellOptions.datetimeFormat, onChange: ( e ) => setCell( 'datetimeFormat', e.target.value ) } ) ),
					field( __( 'Time format', 'nucleo' ),
						h( 'input', { className: 'nc-input', type: 'text', value: cellOptions.timeFormat, onChange: ( e ) => setCell( 'timeFormat', e.target.value ) } ) ) );
			}

			/** Passo 4: l'anteprima gira da sola all'ingresso nel passo. */
			function renderPreview() {
				return h( 'div', { className: 'nc-stack' },
					h( 'p', null, __( 'The preview checks every row without saving anything.', 'nucleo' ) ),
					renderResults() );
			}

			/** Passo 5: conferma con i contatori dell'anteprima, poi l'import vero con Stop. */
			function renderImport() {
				return h( 'div', { className: 'nc-stack' },
					! importStarted && h( 'p', null, __( 'Start the import when the preview looks right.', 'nucleo' ) ),
					renderResults(),
					! importStarted && h( 'div', { className: 'nc-actions' },
						h( 'button', {
							type: 'button',
							className: 'nc-btn nc-btn--primary',
							disabled: ! run || running || !! run.error || ! run.finished,
							onClick: () => setConfirmOpen( true ),
						}, __( 'Import', 'nucleo' ) ) ),
					importStarted && running && h( 'div', { className: 'nc-actions' },
						h( 'button', {
							type: 'button',
							className: 'nc-btn nc-btn--danger',
							onClick: () => {
								stopRef.current = true;
							},
						}, __( 'Stop', 'nucleo' ) ) ),
					importStarted && ! running && h( 'div', { className: 'nc-actions' },
						h( 'button', {
							type: 'button',
							className: 'nc-btn nc-btn--secondary',
							onClick: () => {
								setType( '' );
								setNotice( null );
								clearJob();
								setStep( 1 );
							},
						}, __( 'Import another file', 'nucleo' ) ) ),
					confirmOpen && run && h( Confirm, {
						title: __( 'Start the import?', 'nucleo' ),
						message: sprintf(
							/* translators: 1: rows to create, 2: rows to update, 3: unchanged rows, 4: skipped rows, 5: failed rows */
							__( 'Preview: create %1$d, update %2$d, unchanged %3$d, skipped %4$d, failed %5$d. Continue?', 'nucleo' ),
							run.counts.created, run.counts.updated, run.counts.unchanged, run.counts.skipped, run.counts.failed ),
						confirmLabel: __( 'Import', 'nucleo' ),
						onConfirm: () => {
							setConfirmOpen( false );
							startRun( false );
						},
						onCancel: () => setConfirmOpen( false ),
					} ) );
			}

			const stepLabels = [ __( 'File', 'nucleo' ), __( 'Mapping', 'nucleo' ), __( 'Rules', 'nucleo' ), __( 'Preview', 'nucleo' ), __( 'Import', 'nucleo' ) ];
			const canNext = {
				1: !! job && ! busy,
				2: !! job && problemCount === 0,
				3: cellValid,
				4: !! run && run.finished && ! run.error,
			};
			const body = h( 'div', { className: 'nc-stack' }, [ renderFile, renderMapping, renderRules, renderPreview, renderImport ][ step - 1 ]() );
			const backDisabled = busy || running || ( step === 5 && importStarted );

			return h( Card, { title: __( 'Import from CSV', 'nucleo' ) },
				notice && h( Notice, { tone: notice.tone, onClose: () => setNotice( null ) }, notice.text ),
				h( 'ol', { className: 'nc-steps' },
					stepLabels.map( ( label, i ) => h( 'li', { key: label, 'aria-current': step === i + 1 ? 'step' : undefined }, label ) ) ),
				body,
				h( 'div', { className: 'nc-actions' },
					step > 1 && h( 'button', {
						type: 'button',
						className: 'nc-btn nc-btn--secondary',
						disabled: backDisabled,
						onClick: () => setStep( step - 1 ),
					}, __( 'Back', 'nucleo' ) ),
					step >= 3 && job && h( 'button', {
						type: 'button',
						className: 'nc-btn nc-btn--secondary',
						onClick: downloadSettings,
					}, __( 'Download settings (.json)', 'nucleo' ) ),
					step < 5 && h( 'button', {
						type: 'button',
						className: 'nc-btn nc-btn--primary',
						disabled: ! canNext[ step ],
						'aria-busy': step === 4 && running ? 'true' : undefined,
						onClick: () => setStep( step + 1 ),
					}, step === 4 ? __( 'Import…', 'nucleo' ) : __( 'Next', 'nucleo' ) ) ) );
		}

		root.nucleoToolsCsv = Object.assign( root.nucleoToolsCsv || {}, { ImportWizard } );
	}
} )();
