/**
 * Cortex Knowledge. All server and model content is inserted as text.
 */
( function () {
	'use strict';

	const root = document.getElementById( 'wp-cortex-knowledge' );
	if ( ! root ) {
		return;
	}
	const { __, _n, sprintf } = wp.i18n;
	const path = '/wp-cortex/v1/knowledge';
	const tabs = {
		entries: [ 'book-alt', __( 'Entries', 'wp-cortex' ), __( 'Manage what the visitor chat can share and how it responds. These entries apply only to visitor conversations.', 'wp-cortex' ) ],
		behavior: [ 'admin-users', __( 'Agent behavior', 'wp-cortex' ), __( 'Choose how the visitor assistant advises people, checks facts and responds to their preferences.', 'wp-cortex' ) ],
		search: [ 'search', __( 'Test search', 'wp-cortex' ), __( 'Check which public pages and active information entries match a question before generating a reply.', 'wp-cortex' ) ],
		chat: [ 'format-chat', __( 'Test chat', 'wp-cortex' ), __( 'Try a visitor conversation and inspect the information and instructions sent to the assistant.', 'wp-cortex' ) ],
		analyze: [ 'chart-bar', __( 'Analyze', 'wp-cortex' ), __( 'Review issues that could affect visitor replies and check whether your fixes still work.', 'wp-cortex' ) ]
	};
	const types = { information: __( 'Information', 'wp-cortex' ), instruction: __( 'Instruction', 'wp-cortex' ), rule: __( 'Business rule', 'wp-cortex' ) };
	const status = { draft: __( 'Draft', 'wp-cortex' ), active: __( 'Active', 'wp-cortex' ) };
	let state;
	let report;
	let transcript = [];
	let lastReply;
	let selectedDraft = '';
	let previewBehavior = null;
	let filter = '';
	let query = '';
	let visibility = '';
	let busy = false;

	function el( tag, cls, ...children ) {
		const node = document.createElement( tag );
		node.className = cls || '';
		node.append( ...children );
		return node;
	}
	const box = ( ...children ) => el( 'div', '', ...children );
	const card = ( ...children ) => el( 'div', 'wp-cortex-card', ...children );
	const note = text => el( 'p', 'description', text );
	const badge = ( text, color = '' ) => el( 'span', 'wp-cortex-badge wp-cortex-badge-' + color, text );
	const icon = name => el( 'span', 'dashicons dashicons-' + name );
	const heading = text => el( 'h2', '', text );
	const notice = el( 'div', '' );
	notice.setAttribute( 'role', 'status' );
	const panel = box();
	function message( text, error = false ) {
		notice.className = text ? 'notice inline ' + ( error ? 'notice-error' : 'notice-success' ) : '';
		notice.replaceChildren( ...( text ? [ el( 'p', '', text ) ] : [] ) );
		if ( text ) {
			notice.scrollIntoView( { block: 'nearest' } );
		}
	}
	async function run( action ) {
		if ( busy ) {
			return;
		}
		busy = root.inert = true;
		root.setAttribute( 'aria-busy', 'true' );
		message( '' );
		try {
			await action();
		} catch ( error ) {
			message( error.message || __( 'Request failed. Please try again.', 'wp-cortex' ), true );
		} finally {
			busy = root.inert = false;
			root.removeAttribute( 'aria-busy' );
		}
	}
	const post = ( route, data ) => wp.apiFetch( { path: path + '/' + route, method: 'POST', data } );
	async function refresh() {
		state = await wp.apiFetch( { path } );
	}
	function button( text, action, cls = 'button' ) {
		const node = el( 'button', cls, text );
		node.type = 'button';
		node.onclick = () => run( action );
		return node;
	}
	const primary = ( text, action ) => button( text, action, 'button button-primary' );
	const link = ( text, action ) => button( text, action, 'button-link' );
	function external( text, url ) {
		const a = el( 'a', '', text );
		if ( /^(https?:\/\/|admin\.php\?)/i.test( url ) ) {
			a.href = url;
			a.target = '_blank';
			a.rel = 'noopener noreferrer';
		}
		return a;
	}
	function control( value = '', max = 160, rows = 0 ) {
		const field = el( rows ? 'textarea' : 'input', 'large-text' );
		if ( rows ) {
			field.rows = rows;
		} else {
			field.type = 'text';
		}
		field.maxLength = max;
		field.value = value;
		return field;
	}
	function field( label, node, hint = '' ) {
		const wrap = el( 'label', 'wp-cortex-knowledge-field', el( 'strong', '', label ), node );
		if ( hint ) {
			wrap.append( el( 'span', 'description', hint ) );
		}
		return wrap;
	}
	function select( options, value, label ) {
		const node = el( 'select', '' );
		node.setAttribute( 'aria-label', label );
		for ( const [ key, text ] of Object.entries( options ) ) {
			node.add( new Option( text, key, false, key === value ) );
		}
		return node;
	}
	function group( options, current, change ) {
		const row = el( 'div', 'wp-cortex-segmented' );
		for ( const [ key, text ] of Object.entries( options ) ) {
			const b = button( text, () => change( key ) );
			b.setAttribute( 'aria-pressed', String( current === key ) );
			row.append( b );
		}
		return row;
	}
	const toolbar = ( ...children ) => el( 'div', 'wp-cortex-leads-toolbar', ...children );
	const end = ( ...children ) => el( 'div', 'wp-cortex-leads-toolbar-end', ...children );
	const columns = ( ...children ) => el( 'div', 'wp-cortex-knowledge-columns', ...children );
	function screen( tab ) {
		const nav = el( 'nav', 'nav-tab-wrapper wp-cortex-tabs' );
		for ( const [ key, [ glyph, title ] ] of Object.entries( tabs ) ) {
			const b = button( '', () => ( { entries, behavior, search, chat, analyze } )[ key ](), 'nav-tab' + ( tab === key ? ' nav-tab-active' : '' ) );
			b.append( icon( glyph ), title );
			nav.append( b );
		}
		const h = el( 'h1', 'wp-heading-inline', __( 'Cortex Knowledge', 'wp-cortex' ) );
		root.replaceChildren( h );
		if ( 'entries' === tab ) {
			root.append( button( __( 'Add entry', 'wp-cortex' ), () => editor(), 'page-title-action' ) );
		}
		root.append( el( 'p', 'wp-cortex-intro', tabs[ tab ][2] ), nav, notice, panel );
		panel.replaceChildren();
	}
	function entries() {
		screen( 'entries' );
		const searchBox = control( query );
		searchBox.type = 'search';
		searchBox.placeholder = __( 'Search entries', 'wp-cortex' );
		searchBox.setAttribute( 'aria-label', searchBox.placeholder );
		const options = select( { '': __( 'All statuses', 'wp-cortex' ), ...status }, visibility, __( 'Status', 'wp-cortex' ) );
		const headingRow = el( 'tr', '', ...[ __( 'Entry', 'wp-cortex' ), __( 'Type', 'wp-cortex' ), __( 'Status', 'wp-cortex' ), __( 'Updated', 'wp-cortex' ), __( 'Actions', 'wp-cortex' ) ].map( title => el( 'th', '', title ) ) );
		const body = el( 'tbody', '' );
		function draw() {
			query = searchBox.value;
			visibility = options.value;
			body.replaceChildren();
			for ( const row of state.entries ) {
				const key = row.active ? 'active' : 'draft';
				if ( ( filter && row.type !== filter ) || ( visibility && key !== visibility ) ||
					! ( row.title + ' ' + row.text ).toLowerCase().includes( query.toLowerCase().trim() ) ) {
					continue;
				}
				const tr = el( 'tr', '' );
				const edit = () => editor( row );
				for ( const cell of [
					box( link( row.title, edit ), el( 'div', 'wp-cortex-knowledge-excerpt', row.text ) ),
					box( icon( row.type === 'rule' ? 'clipboard' : ( row.type === 'instruction' ? 'format-chat' : 'book-alt' ) ), ' ', types[ row.type ] ),
					badge( status[ key ], row.active ? 'ok' : '' ), row.updated.slice( 0, 10 ), link( __( 'Edit', 'wp-cortex' ), edit )
				] ) {
					tr.append( el( 'td', '', cell ) );
				}
				body.append( tr );
			}
			if ( ! body.children.length ) {
				const td = el( 'td', '', state.entries.length ? __( 'No matching entries.', 'wp-cortex' ) : __( 'Add your first entry to give the visitor chat facts or instructions.', 'wp-cortex' ) );
				td.colSpan = 5;
				body.append( el( 'tr', '', td ) );
			}
		}
		const filters = { '': __( 'All', 'wp-cortex' ), information: types.information, instruction: __( 'Instructions', 'wp-cortex' ), rule: __( 'Business rules', 'wp-cortex' ) };
		for ( const key of Object.keys( filters ) ) {
			filters[ key ] += ' (' + state.entries.filter( row => ! key || key === row.type ).length + ')';
		}
		searchBox.oninput = options.onchange = draw;
		panel.append(
			toolbar( group( filters, filter, key => { filter = key; entries(); } ), options, end( searchBox, button( __( 'Search', 'wp-cortex' ), draw ) ) ),
			el( 'div', 'wp-cortex-knowledge-table', el( 'table', 'widefat', el( 'thead', '', headingRow ), body ) ),
			note( __( 'Only active entries are used in visitor chat. Drafts stay private.', 'wp-cortex' ) )
		);
		draw();
	}
	function editScreen( title, back, cancel, content ) {
		root.replaceChildren( link( '← ' + back, cancel ), el( 'h1', '', title ), notice, content );
	}
	function editor( row = {} ) {
		const title = control( row.title );
		const text = control( row.text, 4000, 8 );
		const active = select( status, row.active ? 'active' : 'draft', __( 'Status', 'wp-cortex' ) );
		const choices = el( 'div', 'wp-cortex-knowledge-types' );
		let type = row.type || 'information';
		const info = note( '' );
		const hint = note( '' );
		const save = primary( '', () => submit( false ) );
		const test = link( '', () => {
			if ( active.value !== 'active' ) {
				return submit( true );
			}
			resetChat();
			chat( row.title );
		} );
		function labels() {
			const live = active.value === 'active';
			save.textContent = live ? ( row.active ? __( 'Save changes', 'wp-cortex' ) : __( 'Activate entry', 'wp-cortex' ) ) : __( 'Save draft', 'wp-cortex' );
			test.hidden = live && ! row.active;
			test.textContent = live ? __( 'Test saved entry →', 'wp-cortex' ) : __( 'Save and test →', 'wp-cortex' );
			hint.textContent = live ? __( 'Saving makes this entry available to real visitors immediately.', 'wp-cortex' ) : __( 'Drafts are excluded from visitor chat. Save and test privately before activating.', 'wp-cortex' );
			info.textContent = type === 'rule' ? __( 'State the condition, what must be checked and what to do if the evidence is missing. Rules guide the model and cannot authorize actions.', 'wp-cortex' ) : type === 'information' ? __( 'These facts may be shared even when they are not published on a page. Include only public information.', 'wp-cortex' ) : __( 'The assistant receives active instructions with every visitor message. Explain when this rule applies. Do not include secrets.', 'wp-cortex' );
		}
		for ( const [ key, name ] of Object.entries( types ) ) {
			const radio = document.createElement( 'input' );
			radio.type = 'radio';
			radio.name = 'knowledge_type';
			radio.checked = type === key;
			radio.onchange = () => { type = key; labels(); };
			choices.append( el( 'label', '', radio, box( el( 'strong', '', name ), note( key === 'rule' ? __( 'Conditions to verify before making a commitment.', 'wp-cortex' ) : key === 'information' ? __( 'Facts the assistant can share with visitors.', 'wp-cortex' ) : __( 'Rules for how the assistant should respond.', 'wp-cortex' ) ) ) ) );
		}
		active.onchange = labels;
		labels();
		async function submit( preview, remove = false ) {
			if ( remove && ! window.confirm( __( 'Delete this entry permanently?', 'wp-cortex' ) ) ) {
				return;
			}
			const saved = await post( 'entries', { id: row.id, revision: row.revision, title: title.value, text: text.value, type, active: active.value === 'active', action: remove ? 'delete' : 'save' } );
			state.entries = state.entries.filter( item => item.id !== row.id );
			if ( ! remove ) {
				state.entries.unshift( saved );
			}
			resetChat();
			filter = visibility = query = '';
			if ( preview ) {
				selectedDraft = saved.id;
				chat();
			} else {
				entries();
				message( remove ? __( 'Entry deleted.', 'wp-cortex' ) : __( 'Entry saved.', 'wp-cortex' ) );
			}
			report = null;
			if ( remove || ! saved.active || preview ) {
				return;
			}
			try {
				report = await post( 'analyze', { action: 'changed', ids: [ saved.id ] } );
			} catch ( error ) {
				message( __( 'Entry saved. Run the local check again later.', 'wp-cortex' ) );
				return;
			}
			if ( report.findings.length ) {
				notice.firstChild.append( ' ', link( sprintf( __( 'Review findings (%d)', 'wp-cortex' ), report.findings.length ), analyze ) );
			}
		}
		const layout = columns(
			card( el( 'strong', '', __( 'Entry type', 'wp-cortex' ) ), choices, field( __( 'Title', 'wp-cortex' ), title ), field( __( 'Content', 'wp-cortex' ), text ), info ),
			box( card( heading( __( 'Visitor chat', 'wp-cortex' ) ), field( __( 'Status', 'wp-cortex' ), active ), hint, test, toolbar( row.id ? link( __( 'Delete', 'wp-cortex' ), () => submit( false, true ) ) : link( __( 'Cancel', 'wp-cortex' ), entries ), end( save ) ) ),
				card( heading( __( 'Scope', 'wp-cortex' ) ), note( __( 'This entry does not affect the admin chat.', 'wp-cortex' ) ) ) )
		);
		layout.classList.add( 'wp-cortex-knowledge-editor' );
		editScreen( row.id ? __( 'Edit entry', 'wp-cortex' ) : __( 'Add entry', 'wp-cortex' ), __( 'All knowledge entries', 'wp-cortex' ), entries, layout );
	}
	function source( row, highlight = false ) {
		const isPage = row.url || row.type === 'page';
		const entry = state.entries.find( item => item.id === row.id );
		const title = row.id === 'behavior' ? link( row.title, behavior ) : isPage ? external( row.title, row.url ) : ( entry ? link( entry.title, () => editor( entry ) ) : external( row.title, 'admin.php?page=wp-cortex&tab=visitors&section=assistant' ) );
		const node = el( 'div', 'wp-cortex-knowledge-source', box( title, ' ', badge( isPage ? __( 'Public index', 'wp-cortex' ) : types[ row.type ] ) ) );
		if ( row.relevant ) {
			node.append( badge( __( 'Evidence for this finding', 'wp-cortex' ), 'warn' ) );
		}
		if ( row.snippet || row.text ) {
			const text = row.snippet || row.text;
			const excerpt = el( 'p', '' );
			if ( highlight === true ) {
				for ( const part of text.split( /(\d+(?:[.,–—-]\d+)*)/ ) ) {
					excerpt.append( /^\d/.test( part ) ? el( 'mark', '', part ) : part );
				}
			} else {
				excerpt.textContent = text;
			}
			node.append( excerpt );
		}
		if ( row.heading ) {
			node.append( note( row.heading ) );
		}
		if ( row.active === false ) {
			node.append( badge( status.draft, 'warn' ) );
		}
		if ( typeof row.returned === 'boolean' ) {
			node.append( note( row.returned ? __( 'Source recorded in the original turn.', 'wp-cortex' ) : __( 'This source or revision was not recorded in the original turn.', 'wp-cortex' ) ) );
		}
		return node;
	}
	function ask( input, label, fn, ...extra ) {
		const submit = primary( label, fn );
		input.onkeydown = e => {
			if ( e.key === 'Enter' && ! e.isComposing ) {
				e.preventDefault();
				submit.click();
			}
		};
		return toolbar( input, ...extra, submit );
	}
	function search( question = '' ) {
		screen( 'search' );
		const input = control( question, 500 );
		input.placeholder = __( 'Search query', 'wp-cortex' );
		input.setAttribute( 'aria-label', input.placeholder );
		const mode = select( { hybrid: __( 'Hybrid search', 'wp-cortex' ), keyword: __( 'Keyword search', 'wp-cortex' ), semantic: __( 'Semantic search', 'wp-cortex' ) }, 'hybrid', __( 'Search mode', 'wp-cortex' ) );
		const results = columns();
		async function lookup() {
			const q = input.value;
			const found = await post( 'search', { query: q, mode: mode.value } );
			const list = rows => rows.length ? rows.map( source ) : [ note( __( 'No matches.', 'wp-cortex' ) ) ];
			results.replaceChildren( card( heading( __( 'Public index', 'wp-cortex' ) ), ...list( found.pages ) ),
				box( card( heading( __( 'Knowledge', 'wp-cortex' ) ), ...list( found.entries ) ), button( __( 'Test this question in chat →', 'wp-cortex' ), () => { resetChat(); chat( q ); } ) ) );
		}
		panel.append( card( heading( __( 'Search query', 'wp-cortex' ) ), ask( input, __( 'Run search', 'wp-cortex' ), lookup, mode ),
			note( __( 'Hybrid and semantic search may send the query to the embedding provider. Without vectors, search falls back to keywords.', 'wp-cortex' ) ) ), results );
	}
	const roles = {
		general: __( 'Informational assistant', 'wp-cortex' ),
		sales: __( 'Sales adviser', 'wp-cortex' ),
		support: __( 'Customer support', 'wp-cortex' ),
		technical: __( 'Technical support', 'wp-cortex' ),
		custom: __( 'Custom role', 'wp-cortex' )
	};
	const tones = { friendly: __( 'Friendly', 'wp-cortex' ), direct: __( 'Direct', 'wp-cortex' ), formal: __( 'Formal', 'wp-cortex' ) };
	const initiatives = { low: __( 'Answer first', 'wp-cortex' ), guided: __( 'Ask a focused follow-up', 'wp-cortex' ), high: __( 'Guide the conversation', 'wp-cortex' ) };
	const recommendations = { asked: __( 'Recommend when asked', 'wp-cortex' ), offer: __( 'Offer suitable choices', 'wp-cortex' ), off: __( 'Compare facts only', 'wp-cortex' ) };

	function behavior() {
		screen( 'behavior' );
		const config = previewBehavior || state.behavior;
		const role = select( roles, config.role, __( 'Role', 'wp-cortex' ) );
		const custom = control( config.custom, 1500, 4 );
		const customField = field( __( 'Role description', 'wp-cortex' ), custom, __( 'Describe the assistant’s purpose and responsibilities. Do not include secrets.', 'wp-cortex' ) );
		const tone = select( tones, config.tone, __( 'Tone', 'wp-cortex' ) );
		const initiative = select( initiatives, config.initiative, __( 'Initiative', 'wp-cortex' ) );
		const recommend = select( recommendations, config.recommendations, __( 'Recommendations', 'wp-cortex' ) );
		const stock = document.createElement( 'input' );
		stock.type = 'checkbox';
		stock.checked = config.stock;
		const hints = {
			general: __( 'Explain the site and help visitors find what they need.', 'wp-cortex' ),
			sales: __( 'Ask about intended use, budget and constraints. Explain trade-offs and keep the shortlist short.', 'wp-cortex' ),
			support: __( 'Acknowledge the issue and offer the next practical step.', 'wp-cortex' ),
			technical: __( 'Clarify the environment and symptoms, then suggest one reversible check at a time.', 'wp-cortex' )
		};
		const hint = note( '' );
		function sync() {
			customField.hidden = role.value !== 'custom';
			hint.textContent = hints[ role.value ] || '';
			stock.disabled = recommend.value === 'off';
		}
		role.onchange = recommend.onchange = sync;
		sync();
		function values() {
			return { role: role.value, tone: tone.value, initiative: initiative.value, recommendations: recommend.value, custom: custom.value, stock: ! stock.disabled && stock.checked, revision: config.revision };
		}
		function valid() {
			if ( role.value === 'custom' && ! custom.value.trim() ) {
				message( __( 'Describe the custom role first.', 'wp-cortex' ), true );
				return false;
			}
			return true;
		}
		const preview = button( __( 'Test before saving', 'wp-cortex' ), () => {
			if ( valid() ) {
				resetChat();
				previewBehavior = values();
				chat();
			}
		} );
		const save = primary( __( 'Save behavior', 'wp-cortex' ), async () => {
			if ( valid() ) {
				state.behavior = await post( 'behavior', values() );
				resetChat();
				behavior();
				message( __( 'Visitor behavior saved.', 'wp-cortex' ) );
			}
		} );
		const rules = state.entries.filter( row => row.type === 'rule' );
		panel.append( columns(
			card( heading( __( 'Agent profile', 'wp-cortex' ) ), field( __( 'Role', 'wp-cortex' ), role ), hint, customField,
				field( __( 'Tone', 'wp-cortex' ), tone ), field( __( 'Initiative', 'wp-cortex' ), initiative ),
				field( __( 'Recommendations', 'wp-cortex' ), recommend ),
				el( 'label', '', stock, ' ', __( 'Require in-stock products for recommendations', 'wp-cortex' ) ),
				note( __( 'Filters recommendation searches by the public WooCommerce stock status. Missing stock data excludes the product. This does not verify pickup or a specific variation.', 'wp-cortex' ) ),
				toolbar( save, preview, link( __( 'Discard changes', 'wp-cortex' ), () => { resetChat(); behavior(); } ) ),
				note( __( 'Saving applies this profile to new visitor messages immediately.', 'wp-cortex' ) ) ),
			box( card( toolbar( heading( __( 'Business rules', 'wp-cortex' ) ), end( button( __( 'Add rule', 'wp-cortex' ), () => editor( { type: 'rule' } ) ) ) ),
				note( __( 'Each active rule applies to every visitor message. For example, confirm a pickup date only when a source explicitly lists it.', 'wp-cortex' ) ),
				...rules.map( row => toolbar( link( row.title, () => editor( row ) ), end( badge( row.active ? status.active : status.draft, row.active ? 'ok' : '' ) ) ) ) ),
				card( heading( __( 'Conversation context', 'wp-cortex' ) ), note( __( 'The assistant uses preferences and corrections in the current chat history. It checks claims against approved sources and avoids repeating declined offers.', 'wp-cortex' ) ),
					note( __( 'Declining calls or email blocks only that channel. Declining all contact stops collection. Preferences apply while the messages remain in the chat history.', 'wp-cortex' ) ) ) )
		) );
	}
	function resetChat() {
		previewBehavior = null;
		transcript = [];
		selectedDraft = '';
		lastReply = null;
	}
	function chat( question = '' ) {
		screen( 'chat' );
		const profile = previewBehavior || state.behavior;
		function restart() {
			const pending = previewBehavior;
			resetChat();
			previewBehavior = pending;
		}
		if ( previewBehavior ) {
			panel.append( toolbar( badge( __( 'Unsaved behavior preview', 'wp-cortex' ), 'warn' ), link( __( 'Return to profile', 'wp-cortex' ), behavior ), end( button( __( 'Use saved behavior', 'wp-cortex' ), () => { resetChat(); chat(); } ) ) ) );
		}
		const options = { '': __( 'Active entries only', 'wp-cortex' ) };
		state.entries.filter( row => ! row.active ).forEach( row => { options[ row.id ] = row.title; } );
		const draft = select( options, selectedDraft, __( 'Include a draft', 'wp-cortex' ) );
		draft.onchange = () => { restart(); selectedDraft = draft.value; chat( question ); };
		const input = control( question, 2000 );
		input.placeholder = __( 'Ask a visitor question', 'wp-cortex' );
		input.setAttribute( 'aria-label', input.placeholder );
		async function send() {
			const reply = await post( 'chat', { question: input.value, draft: selectedDraft, history: transcript, behavior: previewBehavior } );
			transcript.push( { role: 'user', text: input.value }, { role: 'assistant', text: reply.answer, labels: reply.labels } );
			lastReply = reply;
			chat();
		}
		const messages = card( heading( __( 'Visitor chat', 'wp-cortex' ) ) );
		for ( const item of transcript ) {
			messages.append( el( 'p', 'wp-cortex-knowledge-' + item.role, item.text ) );
		}
		messages.append( ask( input, transcript.length ? __( 'Send', 'wp-cortex' ) : __( 'Run test', 'wp-cortex' ), send ) );
		const context = card( heading( __( 'Sent to the assistant', 'wp-cortex' ) ) );
		context.append( link( roles[ profile.role ], behavior ), note( [ tones[ profile.tone ], initiatives[ profile.initiative ], recommendations[ profile.recommendations ] ].join( ' · ' ) ) );
		if ( lastReply ) {
			const preferences = { unknown: __( 'Unknown', 'wp-cortex' ), offered: __( 'Offered', 'wp-cortex' ), partial: __( 'One channel declined', 'wp-cortex' ), declined: __( 'Declined', 'wp-cortex' ), requested: __( 'Requested', 'wp-cortex' ) };
			context.append( note( sprintf( __( 'Contact preference: %s', 'wp-cortex' ), preferences[ lastReply.trace.state.contact ] ) ) );
			const channels = { phone: __( 'Phone', 'wp-cortex' ), email: __( 'Email', 'wp-cortex' ) };
			for ( const [ channel, choice ] of Object.entries( lastReply.trace.state.channels || {} ) ) {
				context.append( badge( channels[ channel ] + ' · ' + preferences[ choice ], choice === 'declined' ? 'warn' : '' ) );
			}
			if ( lastReply.trace.recheck ) {
				context.append( badge( __( 'Asked to recheck the previous answer', 'wp-cortex' ), 'warn' ) );
			}
			if ( selectedDraft && state.entries.some( row => row.id === selectedDraft && ! row.active ) ) {
				context.append( button( __( 'Review draft for activation', 'wp-cortex' ), () => editor( state.entries.find( row => row.id === selectedDraft ) ) ) );
			}
			if ( lastReply.trace.declined && lastReply.trace.state.contact === 'requested' ) {
				context.append( badge( __( 'Waiting for a channel choice', 'wp-cortex' ), 'warn' ) );
			} else if ( lastReply.trace.declined ) {
				context.append( badge( __( 'Contact declined', 'wp-cortex' ), 'warn' ) );
			}
			context.append( ...lastReply.pages.map( source ), ...lastReply.entries.map( source ) );
			for ( const item of lastReply.trace.queries ) {
				context.append( note( sprintf( __( 'Search query: %s', 'wp-cortex' ), item.query ) + ( item.in_stock ? ' · ' + __( 'In stock only', 'wp-cortex' ) : '' ) ) );
			}
			if ( ! lastReply.pages.length && ! lastReply.entries.length ) {
				context.append( note( __( 'No knowledge entries or pages returned.', 'wp-cortex' ) ) );
			}
			messages.append( link( __( 'Save as a test', 'wp-cortex' ), () => testEditor( { question: transcript.at( -2 ).text } ) ) );
		} else if ( transcript.length ) {
			context.append( note( __( 'A masked exchange is loaded as context. Sending a test shares it with the visitor model. Start over to remove it.', 'wp-cortex' ) ) );
		} else {
			context.append( note( __( 'Pages, information and instructions for the latest turn will appear here.', 'wp-cortex' ) ) );
		}
		panel.append( card( toolbar( __( 'Include a draft', 'wp-cortex' ), draft, end( button( __( 'Start over', 'wp-cortex' ), () => { restart(); chat(); } ) ) ),
			note( __( 'Uses the visitor model and read-only built-in tools. No chats, leads or reports are saved. Changing the draft resets the conversation.', 'wp-cortex' ) ) ), columns( messages, context ) );
	}

	const signals = {
		count: __( 'More choices than requested', 'wp-cortex' ),
		rule: __( 'Numbers differ from an active rule', 'wp-cortex' ),
		price: __( 'Disputed price', 'wp-cortex' ),
		contact: __( 'Contact offered after refusal', 'wp-cortex' ),
		repeat: __( 'Repeated question', 'wp-cortex' ),
		correction: __( 'Visitor correction or frustration', 'wp-cortex' ),
		reversal: __( 'Assistant changed its answer', 'wp-cortex' ),
		absence: __( 'Possible claim of absence', 'wp-cortex' ),
		empty: __( 'Search returned no matches', 'wp-cortex' ),
		stock: __( 'Check product availability', 'wp-cortex' ),
		challenged: __( 'Visitor challenged this answer', 'wp-cortex' )
	};
	const verdict = {
		unchecked: [ __( 'No tool check recorded', 'wp-cortex' ), __( 'Check whether the answer required a lookup and whether the relevant tool was enabled.', 'wp-cortex' ) ],
		scope: [ __( 'Review text is admin-only', 'wp-cortex' ), __( 'Review the public field settings. Keep names and private content excluded. Sync the product after any approved change.', 'wp-cortex' ) ],
		index: [ __( 'Review text missing from both indexes', 'wp-cortex' ), __( 'The public count is positive. Check review permissions, field settings and index synchronization.', 'wp-cortex' ) ],
		behavior: [ __( 'Conversation issue', 'wp-cortex' ), __( 'Review the surrounding exchange. Check whether the assistant verified the correction and respected the visitor’s preferences.', 'wp-cortex' ) ],
		violation: [ __( 'Possible rule violation', 'wp-cortex' ), __( 'Compare the reply with the rule in effect at the time. Test the correction before applying it.', 'wp-cortex' ) ],
		duplicate: [ __( 'Duplicate', 'wp-cortex' ), __( 'Compare the wording and conditions. Keep one source if the two are equivalent.', 'wp-cortex' ) ],
		conflict: [ __( 'Possible conflict', 'wp-cortex' ), __( 'Check which rule applies to this product, date and region before editing either source.', 'wp-cortex' ) ],
		numbers: [ __( 'Different numbers', 'wp-cortex' ), __( 'Related passages contain different numbers. Check the units, dates and conditions.', 'wp-cortex' ) ],
		similar: [ __( 'Similar text', 'wp-cortex' ), __( 'These passages share many words. Check whether both are needed.', 'wp-cortex' ) ],
		gap: [ __( 'Possible knowledge gap', 'wp-cortex' ), __( 'Check the public index. If the answer is missing, create a draft with verified facts.', 'wp-cortex' ) ],
		retrieval: [ __( 'Possible search issue', 'wp-cortex' ), __( 'A matching source today was not recorded in this turn. Try the question in Test search.', 'wp-cortex' ) ],
		answer: [ __( 'Check the answer', 'wp-cortex' ), __( 'A source was returned but the reply may not reflect it. Review the text and test the behavior.', 'wp-cortex' ) ],
		uncertain: [ __( 'Needs review', 'wp-cortex' ), __( 'There is not enough evidence to determine the cause. Review the sources manually.', 'wp-cortex' ) ]
	};
	async function analyze() {
		screen( 'analyze' );
		await refresh();
		panel.append( note( __( 'Checking current sources locally…', 'wp-cortex' ) ) );
		report = await post( 'analyze', { action: 'local' } );
		findings();
	}
	function analysisHeader( saved ) {
		screen( 'analyze' );
		const toggle = group( { findings: sprintf( __( 'Findings (%d)', 'wp-cortex' ), report?.findings.length || 0 ), tests: sprintf( __( 'Saved tests (%d)', 'wp-cortex' ), state.tests.length ) }, saved ? 'tests' : 'findings', key => key === 'tests' ? tests() : analyze() );
		const actions = saved ? [ button( __( 'Add test', 'wp-cortex' ), () => testEditor() ), primary( __( 'Run all tests…', 'wp-cortex' ), runAll ) ] : [ button( __( 'Settings', 'wp-cortex' ), settings ), primary( __( 'Run analysis…', 'wp-cortex' ), review ) ];
		panel.append( toolbar( toggle, end( ...actions ) ) );
	}
	function split( list, detail ) {
		const row = columns( list, detail );
		row.classList.add( 'wp-cortex-knowledge-review' );
		panel.append( row );
	}
	function choice( title, summary, picked, action ) {
		const b = button( '', action, 'wp-cortex-knowledge-item' );
		b.setAttribute( 'aria-pressed', String( picked ) );
		b.append( el( 'strong', '', title ), el( 'span', '', summary ) );
		return b;
	}
	async function review() {
		if ( report.blocked ) {
			message( report.error, true );
			return;
		}
		const count = Math.min( report.pending, report.remaining, 10 );
		if ( state.settings.chats && ! state.settings.provider ) {
			message( __( 'Choose a review provider in Settings before sending conversation excerpts.', 'wp-cortex' ), true );
			return;
		}
		if ( ! count ) {
			message( report.pending ? __( 'Monthly analysis limit reached. Results are partial.', 'wp-cortex' ) : __( 'No new or changed candidates to review.', 'wp-cortex' ) );
			return;
		}
		const config = state.settings.provider ? state.settings : state.visitor;
		const target = [ config.provider, config.model, state.reasoning[ config.reasoning ] || config.reasoning ].filter( Boolean ).join( ' / ' ) || __( 'WordPress automatic provider selection', 'wp-cortex' );
		const summary = sprintf( __( 'Pending items: %1$d. Review with %2$s? Maximum calls this run: %3$d. Calls left this month: %4$d.', 'wp-cortex' ), report.pairs, target, count, report.remaining );
		const privacy = report.chats ? sprintf( __( 'Includes masked text from up to %d recent visitor conversations. Free text may still contain personal data.', 'wp-cortex' ), report.chats ) : '';
		const vectors = report.vectors ? sprintf( __( 'Also includes up to %d active facts for OpenAI embeddings.', 'wp-cortex' ), report.vectors ) : '';
		if ( ! window.confirm( [ summary, __( 'Selected public excerpts, active entries and visitor chat rules may be sent to the review provider.', 'wp-cortex' ), privacy, vectors ].filter( Boolean ).join( '\n\n' ) ) ) {
			return;
		}
		for ( let i = 0; i < count && report.pending && report.remaining; i++ ) {
			message( sprintf( __( 'Analyzing batch %1$d of %2$d…', 'wp-cortex' ), i + 1, count ) );
			try {
				Object.assign( report, await post( 'analyze', { action: 'ai' } ) );
			} catch ( error ) {
				await analyze();
				throw error;
			}
		}
		await analyze();
		message( report.paused || report.pending ? __( 'Partial results. Some items are still awaiting review.', 'wp-cortex' ) : __( 'Review complete.', 'wp-cortex' ) );
	}
	// Only suggest reusable guidance. Never turn a visitor's claim into a published fact.
	function suggestion( item ) {
		if ( item.signals.includes( 'contact' ) ) {
			return { title: __( 'Respect declined contact', 'wp-cortex' ), type: 'rule', text: __( 'After a visitor declines contact, continue helping in chat. Wait for an explicit request before offering a callback or asking for details again.', 'wp-cortex' ) };
		}
		if ( item.signals.includes( 'stock' ) ) {
			return { title: __( 'Verify availability before recommending', 'wp-cortex' ), type: 'rule', text: __( 'Recommend only products with confirmed stock. Check the requested variant separately. Never promise pickup based on stock alone.', 'wp-cortex' ) };
		}
		if ( item.signals.includes( 'count' ) ) {
			return { title: __( 'Respect the requested number of choices', 'wp-cortex' ), type: 'instruction', text: __( 'When the visitor asks for a specific number of suggestions, keep the entire reply within that limit. Count alternatives outside the list too.', 'wp-cortex' ) };
		}
		if ( item.signals.includes( 'price' ) ) {
			return { title: __( 'Check the quoted price', 'wp-cortex' ), type: 'rule', text: __( 'Verify the exact variant, currency, sale price and surcharges before quoting a total. Explain any missing price information.', 'wp-cortex' ) };
		}
		if ( [ 'unchecked', 'answer' ].includes( item.status ) ) {
			return { title: __( 'Check the exact page', 'wp-cortex' ), type: 'instruction', text: __( 'Look up the exact item before claiming a detail is missing. Check counts separately from review text. Explain when only part of the page is available.', 'wp-cortex' ) };
		}
		if ( item.signals.includes( 'repeat' ) ) {
			return { title: __( 'Handle repeated questions', 'wp-cortex' ), type: 'instruction', text: __( 'When the visitor repeats a question, identify what the last reply missed. Answer that part directly or ask one clarifying question.', 'wp-cortex' ) };
		}
		if ( item.signals.some( signal => [ 'challenged', 'correction', 'reversal' ].includes( signal ) ) ) {
			return { title: __( 'Verify corrections', 'wp-cortex' ), type: 'instruction', text: __( 'When challenged, check the relevant page again before changing an answer. Explain what the evidence confirms and what remains uncertain.', 'wp-cortex' ) };
		}
		if ( item.signals.includes( 'absence' ) || item.signals.includes( 'empty' ) ) {
			return { title: __( 'Retry incomplete searches', 'wp-cortex' ), type: 'instruction', text: __( 'Try an alternative spelling or a shorter query before concluding a search. If no match is found, ask for clarification without claiming the item does not exist.', 'wp-cortex' ) };
		}
		if ( item.status === 'violation' || item.status === 'behavior' ) {
			return { title: __( 'Check stated conditions', 'wp-cortex' ), type: 'instruction', text: __( 'Before offering the next step, check the relevant business conditions and the visitor’s latest constraints. Ask about any decisive missing detail.', 'wp-cortex' ) };
		}
		return null;
	}
	async function openFinding( index, id = report.findings[ index ].id ) {
		const item = report.findings[ index ];
		if ( item.kind === 'turn' && ( ! item.sources || id !== item.id ) ) {
			const { finding } = await post( 'analyze', { action: 'detail', ids: [ id ] } );
			if ( ! finding ) {
				return analyze();
			}
			report.findings[ index ] = { ...finding, exchanges: item.exchanges };
		}
		findings( index );
	}
	function findings( index = 0 ) {
		analysisHeader( false );
		const list = card( heading( __( 'Needs review', 'wp-cortex' ) ) );
		for ( const [ i, item ] of report.findings.entries() ) {
			const count = new Set( Object.values( item.exchanges ).map( exchange => exchange.chat ) ).size;
			list.append( choice( item.question || item.sources.map( s => s.title ).join( ' · ' ), ( item.status === 'behavior' && item.signals.length ? signals[ item.signals[0] ] : verdict[ item.status ][0] ) + ( count ? ' · ' + sprintf( _n( '%d chat', '%d chats', count, 'wp-cortex' ), count ) : '' ), i === index, () => openFinding( i ) ) );
		}
		const item = report.findings[ index ];
		if ( item ) {
			const [ title, hint ] = verdict[ item.status ];
			const detail = card( toolbar( heading( title ), end( badge( item.ai ? __( 'AI review', 'wp-cortex' ) : __( 'Local check', 'wp-cortex' ), 'warn' ) ) ), note( hint ) );
			if ( item.question ) {
				if ( Object.keys( item.exchanges ).length > 1 ) {
					const options = {};
					for ( const [ id, exchange ] of Object.entries( item.exchanges ) ) {
						options[ id ] = [ sprintf( __( 'Chat #%d', 'wp-cortex' ), exchange.chat ), sprintf( __( 'Exchange %d', 'wp-cortex' ), exchange.turn ), exchange.question ].join( ' · ' );
					}
					const label = __( 'Exchanges in this group', 'wp-cortex' );
					const picker = select( options, item.id, label );
					picker.onchange = () => run( () => openFinding( index, picker.value ) );
					detail.append( field( label, picker ) );
				}
				detail.append( toolbar( badge( sprintf( __( 'Exchange %d', 'wp-cortex' ), item.turn ) ), ...item.signals.map( key => badge( signals[ key ], 'warn' ) ) ) );
				if ( item.signals.includes( 'stock' ) ) {
					detail.append( note( __( 'Check the cited products and the original search. Current stock cannot prove availability at the time of the reply.', 'wp-cortex' ) ) );
				}
				if ( item.previous ) {
					detail.append( el( 'details', '', el( 'summary', '', __( 'Previous exchange', 'wp-cortex' ) ), el( 'p', '', item.previous.question ), el( 'p', '', item.previous.answer ) ) );
				}
				if ( item.rule ) {
					detail.append( source( item.rule ) );
				}
				detail.append( heading( item.question ), el( 'p', '', item.answer ), note( __( 'The reply is not a source of facts. Current sources may differ from the originals.', 'wp-cortex' ) ) );
				if ( item.followup ) {
					detail.append( el( 'strong', '', __( 'Next visitor message', 'wp-cortex' ) ), el( 'p', '', item.followup ) );
				}
				if ( ! item.trace ) {
					detail.append( note( __( 'No search trace for this turn. The original cause is unknown.', 'wp-cortex' ) ) );
				} else {
					if ( item.trace.tools ) {
						detail.append( note( sprintf( __( 'Tools attempted: %s', 'wp-cortex' ), item.trace.tools.join( ', ' ) || '—' ) ) );
					}
					for ( const [ id, read ] of Object.entries( item.trace.reads || {} ) ) {
						detail.append( note( sprintf( read.truncated ? __( 'Read page #%s (partial)', 'wp-cortex' ) : __( 'Read page #%s', 'wp-cortex' ), id ) ) );
					}
					for ( const q of item.trace.queries ) {
						detail.append( note( sprintf( __( 'Query: %1$s · Returned page IDs: %2$s', 'wp-cortex' ), q.query, q.pages.join( ', ' ) || '—' ) + ( q.in_stock ? ' · ' + __( 'In stock only', 'wp-cortex' ) : '' ) ) );
					}
				}
				detail.append( external( sprintf( __( 'Chat #%d', 'wp-cortex' ), item.chat ), 'admin.php?page=wp-cortex-visitor-chats#chat=' + item.chat ) );
			}
			for ( const [ id, issue ] of Object.entries( item.diagnostics || {} ) ) {
				detail.append( heading( '#' + id + ' · ' + verdict[ issue ][0] ), note( verdict[ issue ][1] ) );
			}
			detail.append( ...item.sources.map( row => source( row, item.local === 'numbers' ) ) );
			const prompt = item.question || item.sources[0].title;
			const actions = toolbar(
				primary( __( 'Recheck', 'wp-cortex' ), analyze ),
				button( __( 'Test search', 'wp-cortex' ), () => search( prompt ) ),
				button( __( 'Test in chat', 'wp-cortex' ), () => { resetChat(); chat( prompt ); } )
			);
			if ( item.question ) {
				if ( item.signals.includes( 'stock' ) && ! state.behavior.stock && state.behavior.recommendations !== 'off' ) {
					actions.append( button( __( 'Test in-stock filter', 'wp-cortex' ), () => {
						resetChat();
						previewBehavior = { ...state.behavior, stock: true };
						chat( prompt );
					} ) );
				}
				if ( item.previous ) {
					actions.append( button( __( 'Test with previous exchange', 'wp-cortex' ), () => {
						resetChat();
						transcript = [ { role: 'user', text: item.previous.question }, { role: 'assistant', text: item.previous.answer } ];
						chat( prompt );
					} ) );
				}
				if ( [ 'behavior', 'violation', 'answer' ].includes( item.status ) ) {
					actions.append( button( __( 'Review behavior', 'wp-cortex' ), behavior ) );
				}
				const proposed = suggestion( item );
				if ( proposed ) {
					detail.append( heading( __( 'Suggested guidance', 'wp-cortex' ) ), el( 'p', '', proposed.text ), note( __( 'Review existing instructions before adding this suggestion. Nothing is saved automatically.', 'wp-cortex' ) ) );
					actions.append( button( __( 'Edit suggestion', 'wp-cortex' ), () => editor( proposed ) ) );
					actions.append( button( __( 'Save draft and test', 'wp-cortex' ), async () => {
						const draft = await post( 'entries', { ...proposed, active: false } );
						state.entries.unshift( draft );
						resetChat();
						selectedDraft = draft.id;
						if ( item.previous ) {
							transcript = [ { role: 'user', text: item.previous.question }, { role: 'assistant', text: item.previous.answer } ];
						}
						chat( prompt );
					} ) );
				}
				actions.append( button( __( 'Create draft', 'wp-cortex' ), () => editor( { title: item.question.slice( 0, 160 ), type: item.status === 'violation' ? 'rule' : ( [ 'behavior', 'answer' ].includes( item.status ) ? 'instruction' : 'information' ) } ) ) );
			}
			actions.append( end( link( item.question ? __( 'Dismiss this exchange', 'wp-cortex' ) : __( 'Dismiss finding', 'wp-cortex' ), async () => {
				report = await post( 'analyze', { action: 'dismiss', ids: [ item.id ] } );
				findings();
			} ) ) );
			detail.append( actions );
			split( list, detail );
		} else {
			panel.append( card( heading( __( 'No current findings', 'wp-cortex' ) ), note( __( 'The local check flags matching text and differing numbers. Run analysis to review pending candidates with AI.', 'wp-cortex' ) ) ) );
		}
		panel.append( note( sprintf( __( 'Active entries: %1$d · Recent conversations: %2$d · Pending calls: %3$d · Calls left this month: %4$d', 'wp-cortex' ), report.entries, report.chats, report.pending, report.remaining ) ) );
		if ( report.chats ) {
			panel.append( note( sprintf( __( 'Text exchanges scanned locally: %d. Flagged exchanges are prioritized for AI review.', 'wp-cortex' ), report.turns ) ) );
		}
		panel.append( note( sprintf( __( 'Calls this month · Targeted: %1$d · Deep: %2$d · Embeddings: %3$d · Failed or partial: %4$d', 'wp-cortex' ), report.usage.targeted, report.usage.deep, report.usage.vectors, report.usage.failed ) ) );
		if ( report.paused ) {
			panel.append( note( sprintf( __( 'Paused after errors: %d. Fix provider settings before retrying.', 'wp-cortex' ), report.paused ) ) );
		}
		if ( report.paused || report.blocked ) {
			panel.append( button( __( 'Return paused items to queue', 'wp-cortex' ), async () => {
				report = await post( 'analyze', { action: 'retry' } );
				findings();
			} ) );
		}
		if ( report.last ) {
			panel.append( note( sprintf( __( 'Last provider request: %s', 'wp-cortex' ), report.last ) ) );
		}
		if ( report.limited ) {
			panel.append( note( __( 'Partial review. Showing up to 800 candidates and 25 public duplicate groups.', 'wp-cortex' ) ) );
		}
		if ( report.error ) {
			panel.append( note( report.error ) );
		}
	}
	function settings() {
		const config = state.settings;
		const providers = { '': __( 'Use visitor model (manual reviews only)', 'wp-cortex' ) };
		for ( const [ id, data ] of Object.entries( state.providers ) ) {
			providers[ id ] = data.name;
		}
		const provider = select( providers, config.provider, __( 'Provider', 'wp-cortex' ) );
		const model = control( config.model, 200 );
		const reasoning = select( { '': __( 'Model default', 'wp-cortex' ) }, '', __( 'Reasoning', 'wp-cortex' ) );
		const effort = field( __( 'Reasoning', 'wp-cortex' ), reasoning );
		function updateLevels( saved ) {
			reasoning.length = 1;
			for ( const level of state.providers[ provider.value ]?.levels || [] ) {
				reasoning.add( new Option( state.reasoning[ level ] || level, level, false, level === saved ) );
			}
			model.oninput();
		}
		model.oninput = () => {
			effort.hidden = ! model.value.trim() || reasoning.length < 2;
			if ( effort.hidden ) {
				reasoning.value = '';
			}
		};
		updateLevels( config.reasoning );
		const catalog = el( 'datalist', '' );
		catalog.id = 'wp-cortex-knowledge-models';
		model.setAttribute( 'list', catalog.id );
		const load = button( __( 'Load models', 'wp-cortex' ), async () => {
			const result = await wp.apiFetch( { path: '/wp-cortex/v1/chat/models?provider=' + encodeURIComponent( provider.value ) } );
			catalog.replaceChildren( ...result.models.map( row => new Option( row.name, row.id ) ) );
			message( __( 'Choose a model in the model field.', 'wp-cortex' ) );
		} );
		provider.onchange = () => {
			model.value = '';
			updateLevels();
			catalog.replaceChildren();
			load.disabled = model.disabled = ! provider.value;
		};
		load.disabled = model.disabled = ! provider.value;
		const depth = select( { targeted: __( 'Targeted · flagged cases', 'wp-cortex' ), deep: __( 'Deep · include routine exchanges and related sources', 'wp-cortex' ) }, config.depth, __( 'AI review depth', 'wp-cortex' ) );
		const schedule = select( { off: __( 'Off', 'wp-cortex' ), daily: __( 'Daily', 'wp-cortex' ), weekly: __( 'Weekly', 'wp-cortex' ), monthly: __( 'Monthly', 'wp-cortex' ) }, config.schedule, __( 'Scheduled AI review', 'wp-cortex' ) );
		const limit = control( config.limit );
		limit.type = 'number';
		limit.min = 1;
		limit.max = 1000;
		const chats = document.createElement( 'input' );
		const vectors = document.createElement( 'input' );
		chats.type = vectors.type = 'checkbox';
		chats.disabled = ! state.logging;
		chats.checked = state.logging && config.chats;
		vectors.disabled = ! state.embeddings;
		vectors.checked = state.embeddings && config.vectors;
		const save = primary( __( 'Save settings', 'wp-cortex' ), async () => {
			await post( 'settings', { provider: provider.value, model: model.value, reasoning: reasoning.value, limit: Number( limit.value ), depth: depth.value, schedule: schedule.value, chats: chats.checked, vectors: vectors.checked } );
			await analyze();
			message( __( 'Analysis settings saved.', 'wp-cortex' ) );
		} );
		editScreen( __( 'Analysis settings', 'wp-cortex' ), __( 'Analyze', 'wp-cortex' ), analyze, card(
			field( __( 'AI review depth', 'wp-cortex' ), depth, __( 'The local check runs without AI. Manual and scheduled AI reviews use the selected depth.', 'wp-cortex' ) ),
			field( __( 'Review provider', 'wp-cortex' ), provider, __( 'Choose a provider for scheduled reviews or to send conversation excerpts for AI review.', 'wp-cortex' ) ),
			field( __( 'Model ID', 'wp-cortex' ), model, __( 'Leave empty for the provider default.', 'wp-cortex' ) ), catalog, toolbar( load ),
			effort,
			field( __( 'Scheduled AI review', 'wp-cortex' ), schedule, state.next ? sprintf( __( 'Next scheduled run: %s', 'wp-cortex' ), state.next ) : '' ),
			field( __( 'Monthly analysis call limit', 'wp-cortex' ), limit, __( 'Includes manual and scheduled reviews, embedding batches and failed requests. Test chat, saved tests and search queries use separate calls.', 'wp-cortex' ) ),
			el( 'label', '', chats, ' ', __( 'Analyze recent visitor conversations and record search traces', 'wp-cortex' ) ),
			note( __( 'Requires conversation logging. Scans retained text across the latest 50 conversations. AI review sends masked excerpts, nearby messages, search terms, rules and public sources to the selected provider. Contact fields, IP metadata, images, attribution and notes are excluded. Masking free text is imperfect.', 'wp-cortex' ) ),
			el( 'label', '', vectors, ' ', __( 'Send active information to OpenAI for embeddings during analysis', 'wp-cortex' ) ),
			note( __( 'Requires site embeddings. Drafts and instructions are excluded from embedding requests.', 'wp-cortex' ) ),
			toolbar( save, button( __( 'Cancel', 'wp-cortex' ), analyze ) )
		) );
	}
	function testEditor( row = {} ) {
		const fields = {
			title: control( row.title ),
			question: control( row.question, 500, 2 ),
			expected: control( row.expected, 300 ),
			forbidden: control( row.forbidden, 300 ),
			source: control( row.source, 500 )
		};
		async function submit( remove ) {
			if ( remove && ! window.confirm( __( 'Delete this test and its results?', 'wp-cortex' ) ) ) {
				return;
			}
			const data = { id: row.id, revision: row.revision, action: remove ? 'delete' : 'save' };
			for ( const [ key, input ] of Object.entries( fields ) ) {
				data[ key ] = input.value;
			}
			const saved = await post( 'tests', data );
			await refresh();
			if ( ! report ) {
				report = await post( 'analyze', { action: 'local' } );
			}
			tests( saved.id );
		}
		editScreen( row.id ? __( 'Edit test', 'wp-cortex' ) : __( 'Add test', 'wp-cortex' ), __( 'Saved tests', 'wp-cortex' ), () => tests(), card(
			field( __( 'Title', 'wp-cortex' ), fields.title ), field( __( 'Question', 'wp-cortex' ), fields.question ),
			field( __( 'Required phrase', 'wp-cortex' ), fields.expected, __( 'Use a short, exact phrase. Phrase checks ignore case and do not assess meaning.', 'wp-cortex' ) ),
			field( __( 'Forbidden phrase (optional)', 'wp-cortex' ), fields.forbidden ),
			field( __( 'Expected source title (optional)', 'wp-cortex' ), fields.source, __( 'Must match a page or entry sent to the model. Tests always use active entries. Editing resets earlier results.', 'wp-cortex' ) ),
			toolbar( primary( __( 'Save test', 'wp-cortex' ), () => submit( false ) ), button( __( 'Cancel', 'wp-cortex' ), () => tests() ), row.id ? end( link( __( 'Delete', 'wp-cortex' ), () => submit( true ) ) ) : '' )
		) );
	}
	async function runTest( item ) {
		const result = await post( 'tests', { id: item.id, revision: item.revision, action: 'run' } );
		state.tests[ state.tests.indexOf( item ) ] = result;
		tests( item.id );
	}
	async function runAll() {
		if ( state.tests.length && window.confirm( sprintf( __( 'Run %d tests with the visitor model? Each test can use up to six model calls plus embedding requests.', 'wp-cortex' ), state.tests.length ) ) ) {
			for ( const item of state.tests ) {
				await runTest( item );
			}
			message( __( 'Tests completed.', 'wp-cortex' ) );
		}
	}
	function tests( id ) {
		analysisHeader( true );
		const current = state.tests.find( item => item.id === id ) || state.tests[0];
		if ( ! current ) {
			panel.append( card( heading( __( 'No saved tests yet', 'wp-cortex' ) ), note( __( 'Save questions and the facts you expect to appear in replies.', 'wp-cortex' ) ) ) );
			return;
		}
		const list = card( heading( __( 'Saved questions', 'wp-cortex' ) ) );
		const label = result => result ? ( result.passed ? __( 'Passed', 'wp-cortex' ) : __( 'Needs review', 'wp-cortex' ) ) : __( 'Not run yet', 'wp-cortex' );
		for ( const row of state.tests ) {
			list.append( choice( row.title, label( row.latest ), row === current, () => tests( row.id ) ) );
		}
		const detail = card( heading( current.title ), el( 'p', '', current.question ), note( sprintf( __( 'Required phrase: %s', 'wp-cortex' ), current.expected ) ) );
		if ( current.forbidden ) {
			detail.append( note( sprintf( __( 'Forbidden phrase: %s', 'wp-cortex' ), current.forbidden ) ) );
		}
		if ( current.source ) {
			detail.append( note( sprintf( __( 'Expected source: %s', 'wp-cortex' ), current.source ) ) );
		}
		for ( const [ key, title ] of [ [ 'previous', __( 'Previous reply', 'wp-cortex' ) ], [ 'latest', __( 'Latest reply', 'wp-cortex' ) ] ] ) {
			const res = current[ key ];
			if ( res ) {
				detail.append( heading( title ), badge( label( res ), res.passed ? 'ok' : 'warn' ), ' ', res.at, el( 'p', 'wp-cortex-knowledge-assistant', res.answer ), note( sprintf( __( 'Sources: %s', 'wp-cortex' ), res.sources.join( ', ' ) || '—' ) ) );
			}
		}
		detail.append( toolbar( primary( __( 'Run test', 'wp-cortex' ), () => runTest( current ) ), button( __( 'Edit test', 'wp-cortex' ), () => testEditor( current ) ) ), note( __( 'Checks exact phrases and source titles using the visitor model. No conversations, leads or reports are saved.', 'wp-cortex' ) ) );
		split( list, detail );
	}
	root.replaceChildren( notice, panel );
	run( async () => { await refresh(); entries(); } );
} )();
