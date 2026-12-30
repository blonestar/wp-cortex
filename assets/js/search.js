/* global wp */
( function () {
	'use strict';

	const root = document.getElementById( 'wp-cortex-search' );
	if ( ! root ) return;
	const { __ } = wp.i18n;
	const tabs = {
		overview: __( 'Search Overview', 'wp-cortex' ), play: __( 'Search Playground', 'wp-cortex' ),
		rank: __( 'Ranking', 'wp-cortex' ), synonyms: __( 'Synonyms', 'wp-cortex' ),
		rules: __( 'Search Rules', 'wp-cortex' ), tests: __( 'Quality tests', 'wp-cortex' ),
		ai: __( 'AI Optimization', 'wp-cortex' ), settings: __( 'Settings', 'wp-cortex' )
	};
	const fields = {
		sku: __( 'SKU', 'wp-cortex' ), title: __( 'Title', 'wp-cortex' ), model: __( 'Model', 'wp-cortex' ),
		alias: __( 'Alternative name', 'wp-cortex' ), category: __( 'Category', 'wp-cortex' ), attributes: __( 'Attributes', 'wp-cortex' ),
		excerpt: __( 'Short description', 'wp-cortex' ), body: __( 'Body', 'wp-cortex' ), review: __( 'Reviews', 'wp-cortex' )
	};
	const actions = {
		add: __( 'Add missing result', 'wp-cortex' ), pin: __( 'Pin to top', 'wp-cortex' ), boost: __( 'Boost', 'wp-cortex' ),
		demote: __( 'Demote', 'wp-cortex' ), exclude: __( 'Exclude', 'wp-cortex' ), link: __( 'Link if empty', 'wp-cortex' ), alias: fields.alias
	};
	const directions = { one: __( 'One way', 'wp-cortex' ), both: __( 'Both ways', 'wp-cortex' ), correct: __( 'Correction', 'wp-cortex' ) };
	const reasons = { featured: __( 'Featured product', 'wp-cortex' ), popularity: __( 'Sales popularity', 'wp-cortex' ),
		spelling: __( 'Original spelling', 'wp-cortex' ), scale: __( 'Inferred units', 'wp-cortex' ), unknown_size: __( 'Size unverified', 'wp-cortex' ), ...fields, ...actions, ...directions, exact: __( 'Exact title', 'wp-cortex' ), typo: __( 'Spelling tolerance', 'wp-cortex' ),
		collision: __( 'Ambiguous SKU', 'wp-cortex' ), stock: __( 'In stock', 'wp-cortex' ), synonym: __( 'Synonym', 'wp-cortex' ),
		variation: __( 'Variation', 'wp-cortex' ), semantic: __( 'Semantic match', 'wp-cortex' ), gap: __( 'Missing offer', 'wp-cortex' ), weight: tabs.rank };
	const labels = { expected: __( 'Expected', 'wp-cortex' ), acceptable: __( 'Acceptable', 'wp-cortex' ), unwanted: __( 'Unwanted', 'wp-cortex' ) };
	const before = __( 'Published', 'wp-cortex' ), after = __( 'Draft', 'wp-cortex' ), queryLabel = __( 'Query', 'wp-cortex' );
	const remove = __( 'Remove', 'wp-cortex' ), empty = __( 'No results', 'wp-cortex' ), count = __( 'Searches', 'wp-cortex' );
	let state, draft, tests, results, report, message = '', tab = 'overview', query = '', products = false, lookup = '', matches = [];
	const undo = [];
	const nativeLabel = __( 'WordPress top five (eligible items)', 'wp-cortex' );
	const unavailable = __( 'Vector search unavailable. Local results only. Excluded from comparison.', 'wp-cortex' );
	const vectorsLabel = __( 'Send eligible queries to OpenAI for this comparison? This uses a separate daily preview allowance.', 'wp-cortex' );
	const productsLabel = __( 'Products only', 'wp-cortex' );
	let titles = {}, overviewFilter = 'all';
	const limit = __( 'Use up to 500 entries per list.', 'wp-cortex' );
	const unrated = __( 'Unrated', 'wp-cortex' );
	const conflict = __( 'Remove expected and acceptable items before choosing an empty result.', 'wp-cortex' );
	const incomplete = __( 'Complete the query and its target before comparing or saving.', 'wp-cortex' );
	let editing = -1, invalid = -1, expanded = false, page = 0, needle = '', filter = 'all';
	const copy = value => JSON.parse( JSON.stringify( value ) );
	const api = ( op, data = {} ) => wp.apiFetch( { path: '/wp-cortex/v1/search-relevance/' + op, method: 'POST', data } );
	function element( tag, text, cls ) {
		const el = document.createElement( tag );
		if ( text !== undefined ) el.textContent = text;
		if ( cls ) el.className = cls;
		return el;
	}
	const note = text => element( 'p', text, 'description' );
	function box( ...children ) {
		const el = element( 'div', undefined, 'wp-cortex-search-row' );
		el.append( ...children );
		return el;
	}
	function panel( title, ...children ) {
		const el = element( 'section' );
		el.append( element( 'h2', title ), ...children );
		return el;
	}
	function button( title, callback, primary = false ) {
		const el = element( 'button', title, primary ? 'button button-primary' : 'button' );
		el.type = 'button';
		el.onclick = () => run( callback );
		return el;
	}
	async function run( callback ) {
		if ( root.inert ) return;
		const previousTab = tab, previousEdit = editing;
		invalid = -1;
		root.inert = true;
		root.setAttribute( 'aria-busy', 'true' );
		message = '';
		try {
			await callback();
			render();
		} catch ( error ) {
			message = error.message;
			render();
		} finally {
			root.inert = false;
			if ( invalid >= 0 ) root.querySelector( '.wp-cortex-loss input' )?.focus();
			else if ( previousTab !== tab || previousEdit !== editing ) root.querySelector( 'section' )?.scrollIntoView( { block: 'nearest' } );
			root.removeAttribute( 'aria-busy' );
		}
	}
	function checkpoint() {
		undo.push( copy( { draft, tests } ) );
		if ( undo.length > 25 ) undo.shift();
		report = results = null;
	}
	function input( label, value, set, options, edit = true ) {
		const wrap = element( 'label', label );
		const el = element( options ? 'select' : 'input' );
		if ( options ) {
			Object.entries( options ).forEach( ( [ key, text ] ) => el.add( new Option( text, key ) ) );
		} else {
			el.type = typeof value === 'boolean' ? 'checkbox' : typeof value === 'number' ? 'number' : 'text';
		}
		if ( el.type === 'checkbox' ) el.checked = value;
		else el.value = value;
		let saved = false;
		el.onblur = () => { saved = false; };
		el.oninput = () => {
			if ( edit && ! saved ) checkpoint();
			saved = true;
			set( el.type === 'checkbox' ? el.checked : el.type === 'number' ? Number( el.value ) : el.value );
		};
		wrap.append( el );
		return wrap;
	}
	function table( columns, rows ) {
		const el = element( 'table', undefined, 'widefat striped' );
		[ columns, ...rows ].forEach( ( row, i ) => {
			const tr = el.insertRow();
			row.forEach( value => {
				const cell = element( i ? 'td' : 'th' );
				cell.append( value instanceof Node ? value : String( value ) );
				tr.append( cell );
			} );
		} );
		return el;
	}
	function load( value ) {
		state = value;
		draft = copy( state.draft );
		tests = copy( state.tests );
		undo.length = 0;
		report = results = null;
	}
	async function save( publish ) {
		validateRules();
		validateTests();
		if ( publish && ! window.confirm( __( 'Publish all draft settings, including any enabled tracking or external services?', 'wp-cortex' ) ) ) return;
		load( await api( publish ? 'publish' : 'draft', { draft, tests, revision: state.revision } ) );
		message = publish ? __( 'Search settings published.', 'wp-cortex' ) : __( 'Draft and tests saved.', 'wp-cortex' );
	}
	function clearPreview() {
		results = null;
		lookup = '';
		matches = [];
		expanded = false;
		root.querySelectorAll( '.wp-cortex-play-output' ).forEach( node => node.remove() );
	}
	function openQuery( text ) {
		query = text;
		tab = 'play';
		editing = -1;
		products = !! findTest( text )?.products;
		return preview();
	}
	function validateRules() {
		for ( const key of [ 'rules', 'synonyms' ] ) {
			const index = draft[ key ].findIndex( row => ! row.query.trim() || ( key === 'synonyms' ? ! row.target.trim() :
				row.action !== 'product_name' && ! row.id && ( ! row.category.trim() || ! [ 'boost', 'demote', 'exclude' ].includes( row.action ) ) ) );
			if ( index >= 0 ) {
				tab = key;
				invalid = index;
				throw new Error( tabs[ key ] + ' · ' + ( index + 1 ) + ' · ' + incomplete );
			}
		}
	}
	async function preview( vectors = false ) {
		clearPreview();
		query = query.trim();
		if ( ! query ) throw new Error( __( 'Enter a query to compare results.', 'wp-cortex' ) );
		validateRules();
		results = await api( 'preview', { query, draft, products, vectors } );
	}
	async function rule( text, id, action ) {
		if ( tab !== 'play' ) await openQuery( text );
		if ( ! results || query !== text ) return;
		const replace = results.rules.filter( index => {
			const old = draft.rules[ index ];
			if ( old.action === 'product_name' ) return false;
			return old.id === id || ( [ 'pin', 'link' ].includes( action ) && old.action === action );
		} );
		if ( replace.length ) {
			const previous = replace.map( i => draft.rules[ i ] );
			const names = await api( 'titles', { ids: [ id, ...previous.map( r => r.id ) ] } );
			const describe = r => [ r.query, actions[ r.action ], names[ r.id ] || '#' + r.id ].join( ' · ' );
			if ( ! window.confirm( __( 'Replace the existing rules for this query?', 'wp-cortex' ) + '\n' +
				previous.map( describe ).join( '\n' ) + '\n→ ' + describe( { query: text, action, id } ) ) ) return;
		}
		checkpoint();
		draft.rules = draft.rules.filter( ( r, i ) => ! replace.includes( i ) );
		draft.rules.push( { query: text, id, action, category: '' } );
		await preview();
	}
	function findTest( text ) {
		const key = text.trim().toLowerCase();
		return tests.find( t => t.query.trim().toLowerCase() === key );
	}
	function test( text, weight = 1 ) {
		let row = findTest( text );
		if ( ! row ) {
			if ( tests.length >= 500 ) throw new Error( limit );
			row = { query: text.trim(), weight, products: tab === 'play' && products, expected: [], acceptable: [], unwanted: [], empty: false, share: false };
			tests.push( row );
		}
		return row;
	}
	function rate( row, ids, label ) {
		const selected = [ ...new Set( [ ...( row?.[ label ] || [] ), ...ids ] ) ];
		if ( selected.length > 500 ) throw new Error( limit );
		if ( row?.empty && label !== 'unwanted' && ! window.confirm( __( 'Replace the empty result expectation?', 'wp-cortex' ) ) ) return;
		checkpoint();
		row = row || test( query );
		row.share = false;
		for ( const key of Object.keys( labels ) ) row[ key ] = key === label ? selected : row[ key ].filter( id => ! ids.includes( id ) );
		if ( label !== 'unwanted' ) row.empty = false;
		message = row.query + ' · ' + labels[ label ] + ' · ' + selected.length;
	}
	function disclosure( label, ...children ) {
		const details = element( 'details' );
		details.append( element( 'summary', label ), ...children );
		return details;
	}
	// Turn internal normalized keys back into readable, reusable search phrases.
	function phrase( text ) {
		return text.replace( /\bmillimeters(\d+(?:p\d+)?)\b/g, '$1 mm' )
			.replace( /\bgrams(\d+(?:p\d+)?)\b/g, '$1 g' ).replace( /\b([2-6]) networkg\b/g, '$1G' )
			.replace( /\b(\d+)p(\d+)\b/g, '$1.$2' );
	}
	function result( item, editable, row, selected ) {
		const li = element( 'li' );
		const name = element( 'strong', item.title );
		const current = Object.keys( labels ).find( k => row?.[ k ].includes( item.id ) );
		const heading = element( 'div', undefined, 'wp-cortex-result-title' );
		if ( selected ) {
			const check = element( 'input' );
			check.type = 'checkbox';
			check.setAttribute( 'aria-label', item.title );
			check.onchange = () => check.checked ? selected.add( item.id ) : selected.delete( item.id );
			heading.append( check );
		}
		heading.append( name, element( 'small', '#' + item.id ) );
		if ( current ) heading.append( element( 'span', labels[ current ], 'wp-cortex-rating' ) );
		li.append( heading, note( item.score.toFixed( 1 ) + ' · ' + item.why.map( key => reasons[ key ] ).join( ' + ' ) + ( item.via ? ' → ' + phrase( item.via ) : '' ) ) );
		if ( item.evidence ) {
			li.append( disclosure( __( 'Why this result?', 'wp-cortex' ), note( item.evidence.map( part => {
				const word = part.term === 'networkg' ? 'G' : phrase( part.term );
				return word + ' → ' + reasons[ part.field ] + ' (' + part.points + ')';
			} ).join( ' · ' ) ) ) );
		}
		if ( editable ) {
			const text = query, snapshot = results;
			let action = current || 'expected';
			li.append( box( input( __( 'Action', 'wp-cortex' ), action, v => { action = v; }, { ...labels, ...actions }, false ),
				button( __( 'Apply', 'wp-cortex' ), () => {
					if ( snapshot !== results || text !== query || ! li.isConnected ) return;
					if ( actions[ action ] ) return rule( text, item.id, action );
					return markPreview( [ item.id ], action );
				} ) ) );
		}
		return li;
	}
	function markPreview( ids, label ) {
		if ( ! ids.length ) throw new Error( __( 'Select at least one result.', 'wp-cortex' ) );
		const previous = results;
		rate( findTest( query ), ids, label );
		results = previous;
	}
	function finder( choose ) {
		const list = element( 'ol' );
		const find = async () => {
			matches = [];
			matches = await api( 'preview', { query: lookup, lookup: true, products: tab === 'play' ? products : !! tests[ editing ]?.products } );
			if ( ! matches.length ) message = empty;
		};
		const controls = box( input( __( 'Title or SKU', 'wp-cortex' ), lookup, v => { lookup = v; matches = []; list.replaceChildren(); }, null, false ),
			button( __( 'Find', 'wp-cortex' ), find ) );
		controls.onkeydown = e => { if ( e.key === 'Enter' && e.target.type === 'text' ) run( find ); };
		matches.forEach( item => list.append( choose( item ) ) );
		const picker = disclosure( __( 'Find a missing result', 'wp-cortex' ), controls, list );
		picker.open = !! lookup;
		return picker;
	}
	function baseline() {
		return state.live.enabled ? before : __( 'Cortex baseline', 'wp-cortex' );
	}
	function scopeNote() {
		return note( ( state.live.enabled ? '' : __( 'WordPress search is active. Both columns simulate Cortex.', 'wp-cortex' ) + ' ' ) +
			( tab === 'play' ? ( products ? productsLabel : __( 'All public search content', 'wp-cortex' ) ) : '' ) +
			' ' + __( 'Local comparison by default. WordPress results are limited to eligible public items.', 'wp-cortex' ) );
	}
	function vectorButton( callback ) {
		return button( __( 'Compare with vectors', 'wp-cortex' ), () => {
			if ( window.confirm( vectorsLabel ) ) return callback( true );
		} );
	}
	function playground() {
		const controls = box( input( queryLabel, query, v => { query = v; clearPreview(); }, null, false ),
			input( productsLabel, products, v => { products = v; clearPreview(); }, null, false ),
			button( __( 'Compare', 'wp-cortex' ), preview, true ) );
		if ( state.live.mode !== 'keyword' ) controls.append( vectorButton( preview ) );
		controls.onkeydown = event => {
			if ( event.key === 'Enter' && event.target.type === 'text' ) run( preview );
		};
		root.append( panel( tabs.play, controls ) );
		if ( ! results ) return;
		const output = element( 'div', undefined, 'wp-cortex-play-output' );
		const row = findTest( query );
		const tools = box( button( tabs.tests, () => editTest( query ) ) );
		if ( Math.max( results.before.length, results.after.length ) > 5 ) {
			tools.append( button( expanded ? __( 'Show top five', 'wp-cortex' ) : __( 'Show up to 50', 'wp-cortex' ), () => { expanded = ! expanded; } ) );
		}
		const target = panel( query, scopeNote(), tools, finder( item => result( item, true, row ) ) );
		if ( results.unavailable ) target.append( note( unavailable ) );
		target.append( disclosure( nativeLabel, topFive( results, results.wordpress ) ) );
		output.append( target );
		const grid = element( 'div', undefined, 'wp-cortex-search-grid' );
		const switchSide = element( 'button', baseline(), 'button wp-cortex-switch-side' );
		switchSide.type = 'button';
		switchSide.onclick = () => {
			const showBase = grid.classList.toggle( 'wp-cortex-show-base' );
			switchSide.textContent = showBase ? after : baseline();
		};
		tools.append( switchSide );
		const selected = new Set();
		const visible = results.after.slice( 0, expanded ? 50 : 5 );
		for ( const key of [ 'before', 'after' ] ) {
			const ol = element( 'ol' ), editable = key === 'after';
			const items = editable ? visible : results.before.slice( 0, expanded ? 50 : 5 );
			items.forEach( item => ol.append( result( item, editable, row, editable ? selected : null ) ) );
			const column = panel( editable ? after : baseline() );
			if ( editable && items.length ) {
				let label = 'expected';
				const selectAll = input( __( 'Select visible results', 'wp-cortex' ), false, checked => {
					ol.querySelectorAll( 'input[type=checkbox]' ).forEach( el => { el.checked = checked; el.onchange(); } );
				}, null, false );
				column.append( box( selectAll, input( __( 'Rating', 'wp-cortex' ), label, v => { label = v; }, labels, false ),
					button( __( 'Rate selected', 'wp-cortex' ), () => markPreview( [ ...selected ], label ) ) ) );
			}
			column.append( items.length ? ol : note( empty ) );
			grid.append( column );
		}
		output.append( grid );
		root.append( output );
	}
	function editor() {
		const syn = tab === 'synonyms';
		const ruleActions = { ...actions, product_name: __( 'Match product names only', 'wp-cortex' ) };
		const rows = draft[ tab ];
		const body = panel( tabs[ tab ], note( syn ? __( 'Whole phrases, one expansion only. Corrections replace the original phrase.', 'wp-cortex' ) :
			__( 'Use a public post ID or leave it at zero and enter an indexed category name for boost, demote or exclude. Exclusions win. Unique SKUs outrank pins.', 'wp-cortex' ) ) );
		rows.forEach( ( row, index ) => {
			const line = box( input( queryLabel, row.query, v => { row.query = v; } ),
				input( __( 'Action', 'wp-cortex' ), row.action, v => {
					const redraw = row.action === 'product_name' || v === 'product_name';
					row.action = v;
					if ( v === 'product_name' ) { row.id = 0; row.category = ''; }
					if ( redraw ) render();
				}, syn ? directions : ruleActions ) );
			if ( syn ) line.append( input( __( 'Target phrase', 'wp-cortex' ), row.target, v => { row.target = v; } ) );
			else if ( row.action === 'product_name' ) line.append( note( __( 'For this query, ignore product descriptions, categories and other fields. Exact SKUs and explicit product rules still apply.', 'wp-cortex' ) ) );
			else line.append( input( __( 'Post ID', 'wp-cortex' ), row.id, v => { row.id = v; } ), input( fields.category, row.category, v => { row.category = v; } ) );
			if ( index === invalid ) {
				line.classList.add( 'wp-cortex-loss' );
				line.append( note( incomplete ) );
			}
			line.append( button( tabs.play, () => openQuery( row.query ) ), button( remove, () => { checkpoint(); rows.splice( index, 1 ); } ) );
			body.append( line );
		} );
		body.append( button( __( 'Add entry', 'wp-cortex' ), () => {
			checkpoint();
			rows.push( syn ? { query: '', action: 'one', target: '' } : { query: '', action: 'boost', id: 0, category: '' } );
		} ) );
		root.append( body );
	}
	function ranking() {
		const profiles = { shop: __( 'Store', 'wp-cortex' ), blog: __( 'Blog', 'wp-cortex' ), docs: __( 'Documentation', 'wp-cortex' ), business: __( 'Business', 'wp-cortex' ) };
		const content = panel( tabs.rank, note( __( 'Choose a starting profile, then adjust priorities from 0 to 100. Each term uses its strongest field. Zero disables that signal.', 'wp-cortex' ) ),
			input( __( 'Profile', 'wp-cortex' ), draft.profile, key => {
				draft.profile = key;
				Object.keys( fields ).forEach( ( field, i ) => { draft.weights[ field ] = state.profiles[ key ][ i ]; } );
				render();
			}, profiles ) );
		const grid = box();
		Object.entries( fields ).forEach( ( [ key, name ] ) => grid.append( input( name, draft.weights[ key ], v => { draft.weights[ key ] = v; } ) ) );
		content.append( grid, input( __( 'Small in-stock bonus', 'wp-cortex' ), draft.stock, v => { draft.stock = v; } ),
			input( __( 'Favor featured products', 'wp-cortex' ), !! draft.featured, v => { draft.featured = v; } ),
			input( __( 'Favor popular products', 'wp-cortex' ), !! draft.popularity, v => { draft.popularity = v; } ),
			note( __( 'Bonuses apply only to matching products. Select the corresponding public WooCommerce fields and run Sync first.', 'wp-cortex' ) ) );
		root.append( content );
	}
	function overview() {
		const choices = { all: __( 'All queries', 'wp-cortex' ), empty };
		if ( state.live.stats && state.live.events ) choices.review = __( 'Results without clicks', 'wp-cortex' );
		if ( ! choices[ overviewFilter ] ) overviewFilter = 'all';
		const rows = state.stats.filter( row => overviewFilter === 'all' ||
			( overviewFilter === 'empty' ? row.empty : row.found && ! row.clicks ) ).map( row => {
			const text = phrase( row.query );
			const total = row.found + row.empty;
			const tools = box( button( tabs.tests, () => editTest( text, total ) ) );
			if ( row.suggest ) tools.append( button( actions.boost + ' #' + row.suggest, () => rule( text, row.suggest, 'boost' ) ) );
			return [ button( text, () => openQuery( text ) ), total, row.empty, row.clicks, row.carts, row.purchases,
				row.found && ! row.clicks && state.live.stats && state.live.events ? __( 'Review results', 'wp-cortex' ) : '—', tools ];
		} );
		root.append( panel( tabs.overview, note( __( 'No click is a review signal, not a judgment. Only reviewed changes can affect ranking.', 'wp-cortex' ) ),
			input( __( 'Show', 'wp-cortex' ), overviewFilter, value => { overviewFilter = value; render(); }, choices, false ),
			rows.length ? table( [ queryLabel, count, empty, __( 'Clicks', 'wp-cortex' ), __( 'Added to cart', 'wp-cortex' ), __( 'Purchases', 'wp-cortex' ), __( 'Review', 'wp-cortex' ), tabs.play ], rows ) : note( empty ) ) );
		const history = panel( __( 'Previous settings', 'wp-cortex' ) );
		state.history.forEach( entry => history.append( box( new Date( entry.date ).toLocaleString(),
			button( __( 'Restore to draft', 'wp-cortex' ), () => { checkpoint(); draft = copy( entry.config ); tab = 'settings'; } ) ) ) );
		if ( state.history.length ) root.append( history );
	}
	function grade( t, ids ) {
		const pos = key => ids.findIndex( id => t[ key ].includes( id ) ) + 1;
		const expected = pos( 'expected' ), acceptable = pos( 'acceptable' ), unwanted = pos( 'unwanted' );
		const eligible = t.empty || !! ( t.expected.length || t.acceptable.length );
		const noResults = ! ids.some( Boolean );
		const passed = t.empty ? noResults : ! unwanted && !! ( t.expected.length ? expected : acceptable );
		const hits = key => ids.filter( id => t[ key ].includes( id ) ).length;
		return { expectedCount: hits( 'expected' ), unwantedCount: hits( 'unwanted' ), expected, acceptable, unwanted, empty: noResults, eligible, passed };
	}
	function change( row, result ) {
		const a = grade( row, result.before ), b = grade( row, result.after );
		if ( result.unavailable ) return { gain: false, loss: false, notes: [ unavailable ], graded: a.eligible };
		const notes = [];
		let gain = false, loss = false;
		function delta( positive, text ) {
			if ( positive ) gain = true;
			else loss = true;
			notes.push( text );
		}
		if ( a.empty !== b.empty ) notes.push( b.empty ? __( 'Now empty', 'wp-cortex' ) : __( 'Now has results', 'wp-cortex' ) );
		if ( !! a.unwanted !== !! b.unwanted ) delta( ! b.unwanted, b.unwanted ? __( 'Unwanted result entered top five', 'wp-cortex' ) : __( 'Unwanted result left top five', 'wp-cortex' ) );
		for ( const key of [ 'expected', 'unwanted' ] ) {
			const left = a[ key + 'Count' ], right = b[ key + 'Count' ];
			if ( left !== right ) delta( key === 'expected' ? right > left : right < left, labels[ key ] + ' · ' + left + ' → ' + right );
		}
		if ( a.unwanted && b.unwanted && a.unwanted !== b.unwanted ) delta( b.unwanted > a.unwanted, labels.unwanted + ' #' + a.unwanted + ' → #' + b.unwanted );
		if ( a.passed !== b.passed ) delta( b.passed, b.passed ? __( 'Now passes', 'wp-cortex' ) : __( 'No longer passes', 'wp-cortex' ) );
		// A fallback leaving the list is not a regression when the expected item wins.
		for ( const index of [ 'expected', 'acceptable' ] ) {
			if ( a[ index ] === b[ index ] ) continue;
			const text = labels[ index ] + ' ' + ( a[ index ] || '—' ) + ' → ' + ( b[ index ] || '—' );
			if ( index === 'acceptable' && ( a.expected || b.expected ) ) notes.push( text );
			else delta( ( b[ index ] || 6 ) < ( a[ index ] || 6 ), text );
		}
		if ( ! a.eligible ) notes.push( unrated );
		return { gain, loss, notes, graded: a.eligible };
	}
	function validateTests() {
		const seen = new Set();
		for ( const [ index, row ] of tests.entries() ) {
			const key = row.query.trim().toLowerCase();
			const invalidQuery = ! key || [ ...key ].length > 120;
			if ( invalidQuery || seen.has( key ) || ( row.empty && ( row.expected.length || row.acceptable.length ) ) ) {
				tab = 'tests';
				editing = index;
				throw new Error( seen.has( key ) ? __( 'This query already has a test.', 'wp-cortex' ) :
					invalidQuery ? __( 'Enter a search phrase of 1–120 characters.', 'wp-cortex' ) : conflict );
			}
			seen.add( key );
		}
	}
	async function evaluate( vectors = false ) {
		validateRules();
		validateTests();
		const all = [];
		const status = root.querySelector( '[role=status]' );
		status.textContent = __( 'Comparing queries', 'wp-cortex' );
		status.scrollIntoView( { block: 'center' } );
		report = null;
		for ( let i = 0; i < tests.length; i += 10 ) {
			status.textContent = __( 'Comparing queries', 'wp-cortex' ) + ' · ' + i + ' / ' + tests.length;
			all.push( ...await api( 'evaluate', { draft, vectors, tests: tests.slice( i, i + 10 ) } ) );
		}
		report = all;
		filter = 'all';
		page = 0;
	}
	function totals( weighted ) {
		const headings = [ __( 'Expected first', 'wp-cortex' ), __( 'Expected in top 5', 'wp-cortex' ), __( 'Acceptable first', 'wp-cortex' ),
			__( 'Acceptable in top 5', 'wp-cortex' ), __( 'Unwanted in top 5', 'wp-cortex' ), empty, __( 'Passed', 'wp-cortex' ) ];
		const counts = headings.map( h => [ h, 0, 0, 0, 0 ] );
		let total = 0;
		report.forEach( ( r, i ) => {
			if ( r.unavailable ) return;
			const t = tests[ i ], n = weighted ? t.weight : 1;
			const wpGrade = grade( t, r.wordpress );
			const a = grade( t, r.before ), b = grade( t, r.after );
			total += n;
			function add( cells, eligible, left, right, native ) {
				if ( eligible ) cells[ 4 ] += n;
				if ( native ) cells[ 3 ] += n;
				if ( left ) cells[ 1 ] += n;
				if ( right ) cells[ 2 ] += n;
			}
			add( counts[ 0 ], t.expected.length, a.expected === 1, b.expected === 1, wpGrade.expected === 1 );
			add( counts[ 1 ], t.expected.length, a.expected, b.expected, wpGrade.expected );
			add( counts[ 2 ], t.acceptable.length, a.acceptable === 1, b.acceptable === 1, wpGrade.acceptable === 1 );
			add( counts[ 3 ], t.acceptable.length, a.acceptable, b.acceptable, wpGrade.acceptable );
			add( counts[ 4 ], t.unwanted.length, a.unwanted, b.unwanted, wpGrade.unwanted );
			add( counts[ 5 ], true, a.empty, b.empty, wpGrade.empty );
			add( counts[ 6 ], a.eligible, a.passed, b.passed, wpGrade.passed );
		} );
		const summary = table( [ weighted ? count : __( 'Unique queries', 'wp-cortex' ), baseline(), after, 'WordPress', __( 'Total', 'wp-cortex' ) ], counts );
		summary.classList.add( 'wp-cortex-totals' );
		return disclosure( ( weighted ? count : __( 'Unique queries', 'wp-cortex' ) ) + ' · ' + total + ' · ' + unrated + ' ' + ( total - counts[ 6 ][ 4 ] ), summary );
	}
	function topFive( row, ids ) {
		const first = ids.findIndex( Boolean );
		if ( first < 0 ) return note( empty );
		const list = element( 'ol' );
		ids.forEach( ( id, index ) => {
			if ( ! id ) return;
			const item = element( 'li', row.titles[ id ] || '#' + id );
			item.value = index + 1;
			list.append( item );
		} );
		const title = ( first ? ( first + 1 ) + '. ' : '' ) + row.titles[ ids[ first ] ];
		const more = list.children.length - 1;
		return more ? disclosure( title + ' (+' + more + ')', list ) : element( 'span', title );
	}
	function quality() {
		if ( tests[ editing ] ) return testEditor( tests[ editing ] );
		const body = panel( tabs.tests, scopeNote(), box( button( __( 'Add test', 'wp-cortex' ), () => editTest( '' ) ),
			button( __( 'Run comparison', 'wp-cortex' ), evaluate, true ) ) );
		root.append( body );
		if ( state.live.mode !== 'keyword' ) body.append( vectorButton( evaluate ) );
		if ( ! tests.length ) {
			body.append( note( __( 'Choose a query and mark expected results in the playground to start comparing.', 'wp-cortex' ) ) );
			return;
		}
		const statuses = tests.map( ( t, i ) => report ? change( t, report[ i ] ) : { graded: grade( t, [] ).eligible } );
		const filters = { all: __( 'All queries', 'wp-cortex' ) + ' (' + tests.length + ')' };
		if ( report ) {
			const skipped = report.filter( row => row.unavailable ).length;
			if ( skipped ) body.append( note( unavailable + ' · ' + skipped ) );
			const unique = totals( false );
			unique.open = true;
			body.append( box( unique, totals( true ) ) );
			filters.loss = __( 'Regressions', 'wp-cortex' ) + ' (' + statuses.filter( s => s.loss ).length + ')';
			filters.gain = __( 'Improvements', 'wp-cortex' ) + ' (' + statuses.filter( s => s.gain ).length + ')';
			body.append( box(
				element( 'strong', filters.gain, 'wp-cortex-gain' ),
				element( 'strong', filters.loss, 'wp-cortex-loss' )
			) );
		} else filter = 'all';
		filters.unrated = unrated + ' (' + statuses.filter( s => ! s.graded ).length + ')';
		const list = element( 'div' );
		function draw() {
			const term = needle.trim().toLowerCase();
			const indices = tests.map( ( t, i ) => i ).filter( i => tests[ i ].query.toLowerCase().includes( term ) &&
				( filter === 'all' || ( filter === 'unrated' ? ! statuses[ i ].graded : statuses[ i ][ filter ] ) ) );
			const pages = Math.ceil( indices.length / 15 );
			page = Math.max( 0, Math.min( page, pages - 1 ) );
			list.replaceChildren();
			const nav = box( element( 'strong', queryLabel + ' · ' + indices.length ) );
			if ( page ) nav.append( button( __( 'Previous', 'wp-cortex' ), () => { page--; } ) );
			if ( pages > 1 ) nav.append( element( 'span', ( page + 1 ) + ' / ' + pages ) );
			if ( page + 1 < pages ) nav.append( button( __( 'Next', 'wp-cortex' ), () => { page++; } ) );
			list.append( nav );
			for ( const index of indices.slice( page * 15, page * 15 + 15 ) ) {
				const t = tests[ index ], result = report?.[ index ], status = statuses[ index ];
				const entry = element( 'article', undefined, 'wp-cortex-test' );
				const line = box( element( 'strong', t.query ), note( count + ' · ' + t.weight + ' · ' + ( t.products ? productsLabel : __( 'All public search content', 'wp-cortex' ) ) ),
					button( tabs.play, () => openQuery( t.query ) ), button( __( 'Edit test', 'wp-cortex' ), () => editTest( t.query ) ) );
				entry.append( line );
				if ( result ) {
					const names = element( 'div', undefined, 'wp-cortex-search-grid' );
					for ( const key of [ 'before', 'after' ] ) {
						const col = element( 'div' );
						col.append( note( key === 'before' ? baseline() : after ), topFive( result, result[ key ] ) );
						names.append( col );
					}
					entry.append( names, disclosure( nativeLabel, topFive( result, result.wordpress ) ) );
					if ( status.loss || status.gain ) entry.classList.add( status.loss ? 'wp-cortex-loss' : 'wp-cortex-gain' );
					if ( status.notes.length ) entry.append( element( 'p', status.notes.join( ' · ' ) ) );
				} else if ( ! status.graded ) entry.append( note( unrated ) );
				list.append( entry );
			}
		}
		body.append( box( input( __( 'Filter queries', 'wp-cortex' ), needle, v => { needle = v; page = 0; draw(); }, null, false ),
			input( __( 'Show', 'wp-cortex' ), filter, v => { filter = v; page = 0; draw(); }, filters, false ) ), list );
		draw();
	}
	async function editTest( text, weight = 1 ) {
		let row = findTest( text );
		if ( ! row ) { checkpoint(); row = test( text, weight ); }
		editing = tests.indexOf( row );
		tab = 'tests';
		clearPreview();
		const ids = Object.keys( labels ).flatMap( k => row[ k ] );
		titles = {};
		if ( ids.length && state.ready ) titles = await api( 'titles', { ids } );
	}
	function testEditor( row ) {
		function back() {
			editing = -1;
			clearPreview();
		}
		const content = panel( tabs.tests,
			box( input( queryLabel, row.query, v => {
					row.query = v;
					row.share = false;
					share.querySelector( 'input' ).checked = false;
					lookup = '';
					matches = [];
					content.querySelector( 'details input' ).value = '';
					content.querySelector( 'details ol' ).replaceChildren();
				} ),
				input( productsLabel, !! row.products, v => { row.products = v; row.share = false; clearPreview(); render(); } ),
				input( count, row.weight, v => { row.weight = Math.min( 100000, Math.max( 1, v ) ); } ),
				button( tabs.play, () => openQuery( row.query ) ),
				button( __( 'Back to tests', 'wp-cortex' ), () => { validateTests(); back(); } ),
				button( remove, () => { checkpoint(); tests.splice( editing, 1 ); back(); } ) ) );
		const positive = row.expected.length || row.acceptable.length;
		const blank = input( __( 'Expect no results', 'wp-cortex' ), row.empty, v => { row.empty = v; } );
		blank.querySelector( 'input' ).disabled = !! positive;
		content.append( blank, note( positive ? conflict : __( 'Only tests with a positive rating or an empty expectation count toward passes.', 'wp-cortex' ) ) );
		const large = Object.keys( labels ).some( k => row[ k ].length > 20 );
		const share = input( __( 'Share with AI', 'wp-cortex' ), row.share, v => { row.share = v; } );
		share.querySelector( 'input' ).disabled = large;
		content.append( share, note( __( 'Review before sharing. Tests with more than 20 items in any rating stay local.', 'wp-cortex' ) ) );
		content.append( finder( item => {
			const li = element( 'li' );
			let key = 'expected';
			li.append( box( element( 'strong', item.title ), input( __( 'Rating', 'wp-cortex' ), key, v => { key = v; }, labels, false ),
				button( __( 'Apply', 'wp-cortex' ), () => { titles[ item.id ] = item.title; rate( row, [ item.id ], key ); } ) ) );
			return li;
		} ) );
		for ( const key of Object.keys( labels ) ) {
			const list = element( 'ul' );
			row[ key ].forEach( id => {
				const li = element( 'li' );
				li.append( box( element( 'span', ( titles[ id ] || __( 'Unavailable', 'wp-cortex' ) ) + ' · #' + id ),
					button( remove, () => { checkpoint(); row.share = false; row[ key ] = row[ key ].filter( n => n !== id ); } ) ) );
				list.append( li );
			} );
			const group = disclosure( labels[ key ] + ' · ' + row[ key ].length + ' / 500', list );
			group.open = row[ key ].length > 0 && row[ key ].length <= 5;
			content.append( group );
		}
		root.append( content );
	}
	function settings() {
		root.append( panel( tabs.settings,
			state.outside?.length ? note( __( 'Outside the general Cortex search', 'wp-cortex' ) + ' · ' + state.outside.join( ', ' ) ) : '',
			input( __( 'Use Cortex for the main site search', 'wp-cortex' ), draft.enabled, v => { draft.enabled = v; } ),
			note( __( 'Choose public post types and WooCommerce fields under Settings → Indexing, then run Sync. Theme autocomplete and Store API queries are unchanged.', 'wp-cortex' ) ),
			input( __( 'Search mode', 'wp-cortex' ), draft.mode, v => { draft.mode = v; }, {
				keyword: __( 'Local keywords', 'wp-cortex' ), hybrid: __( 'Hybrid', 'wp-cortex' ), semantic: __( 'Semantic fallback', 'wp-cortex' )
			} ),
			note( __( 'Publishing a vector mode allows descriptive queries to be sent to OpenAI when embeddings are configured. Preview stays local until authorized.', 'wp-cortex' ) ),
			input( __( 'Daily embedding request limit', 'wp-cortex' ), draft.budget, v => { draft.budget = v; } ) ),
		panel( __( 'Local statistics', 'wp-cortex' ),
			input( __( 'Store normalized queries and daily counts', 'wp-cortex' ), draft.stats, v => { draft.stats = v; } ),
			input( __( 'Retention in days (1–90)', 'wp-cortex' ), draft.days, v => { draft.days = v; } ),
			input( __( 'Measure clicks, cart additions and paid returns', 'wp-cortex' ), draft.events, v => { draft.events = v; } ),
			note( __( 'Events require local statistics and WP Consent API statistics consent. Product attribution uses a WooCommerce session for 30 minutes.', 'wp-cortex' ) ) ) );
	}
	function ai() {
		const content = panel( tabs.ai, input( __( 'Allow external analysis of approved tests', 'wp-cortex' ), draft.ai, v => { draft.ai = v; } ),
			input( __( 'Analyze weekly', 'wp-cortex' ), draft.weekly, v => { draft.weekly = v; } ),
			note( __( 'Published settings apply. One request per day, up to 20 saved tests and 900 output tokens. Only the sample below and published weights are sent. Suggestions never publish automatically.', 'wp-cortex' ) ),
			element( 'strong', [ state.provider.provider, state.provider.model ].filter( Boolean ).join( ' / ' ) || __( 'Default summary provider', 'wp-cortex' ) ),
			element( 'pre', JSON.stringify( { weights: state.live.weights, tests: state.sample }, null, 2 ) ),
			button( __( 'Analyze now', 'wp-cortex' ), async () => { state.items = ( await api( 'analyze' ) ).items; } ) );
		state.items.forEach( ( item, index ) => {
			const dismiss = async () => { state.items = ( await api( 'dismiss', { index } ) ).items; };
			content.append( box( [ reasons[ item.action ], item.query, item.target, fields[ item.field ], item.value, item.id, item.reason ].filter( x => x !== undefined ).join( ' · ' ),
				button( __( 'Edit in draft', 'wp-cortex' ), async () => {
					checkpoint();
					if ( item.action === 'weight' ) {
						draft.weights[ item.field ] = item.value;
						tab = 'rank';
					} else {
						tab = item.action === 'one' ? 'synonyms' : 'rules';
						draft[ tab ].push( { ...item, category: '', id: item.id || 0, action: item.action === 'gap' ? 'link' : item.action } );
					}
					await dismiss();
				} ), button( __( 'Dismiss', 'wp-cortex' ), dismiss ) ) );
		} );
		root.append( content );
	}
	function render() {
		root.replaceChildren();
		const status = element( 'p', message );
		status.setAttribute( 'role', 'status' );
		if ( ! state ) { root.append( status ); return; }
		const nav = element( 'nav', undefined, 'nav-tab-wrapper' );
		Object.entries( tabs ).forEach( ( [ key, title ] ) => {
			const link = button( title, () => {
				if ( editing >= 0 ) clearPreview();
				editing = -1;
				tab = key;
			} );
			link.className = 'nav-tab' + ( tab === key ? ' nav-tab-active' : '' );
			nav.append( link );
		} );
		const controls = box( element( 'strong', state.live.enabled ? __( 'Site search enabled', 'wp-cortex' ) : __( 'WordPress search active', 'wp-cortex' ) ),
			button( __( 'Undo', 'wp-cortex' ), () => {
				if ( ! undo.length ) return;
				( { draft, tests } = undo.pop() );
				report = results = null;
				if ( tab === 'play' && query.trim() ) return preview();
			} ),
			button( __( 'Reset draft', 'wp-cortex' ), () => { checkpoint(); draft = copy( state.live ); if ( tab === 'play' && query.trim() ) return preview(); } ),
			button( __( 'Save draft and tests', 'wp-cortex' ), () => save( false ) ),
			button( __( 'Publish changes', 'wp-cortex' ), () => save( true ), true ) );
		root.append( controls, status );
		if ( ! state.ready ) root.append( element( 'p', __( 'Public search index unavailable or outdated. Run Sync. WordPress handles site searches meanwhile.', 'wp-cortex' ), 'notice notice-warning inline' ) );
		root.append( nav );
		( { overview, play: playground, tests: quality, rank: ranking, rules: editor, synonyms: editor, ai, settings } )[ tab ]();
	}
	window.addEventListener( 'beforeunload', event => {
		if ( state && ( JSON.stringify( draft ) !== JSON.stringify( state.draft ) || JSON.stringify( tests ) !== JSON.stringify( state.tests ) ) ) {
			event.preventDefault();
			event.returnValue = '';
		}
	} );
	run( async () => load( await api( 'state' ) ) );
}() );
