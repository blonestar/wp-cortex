// Run with Node from the plugin root. Exercise the shipped functions with editor and browser doubles.
'use strict';

const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const vm = require( 'node:vm' );

function load( file, names, context ) {
	const source = fs.readFileSync( 'assets/js/' + file + '.js', 'utf8' );
	const code = names.map( function ( name ) {
		const start = source.indexOf( 'function ' + name + '(' );
		assert.ok( start >= 0, name );
		return source.slice( start, source.indexOf( '\n\t}', start ) + 3 );
	} ).join( '\n' );
	vm.runInNewContext( code, context );
	return context;
}

const calls = [];
const editor = {
	select: { getCurrentPostId: () => 1 },
	blocks: { getBlockName: id => 'ok' === id ? 'core/paragraph' : null },
	blocksDispatch: { removeBlock: () => calls.push( 'edit' ) }
};
const chat = load( 'chat', [ 'applyContentChanges', 'applyEditorAction', 'handleActions' ], {
	window: { wp: { blocks: {} } },
	__: text => text,
	blockEditor: () => editor,
	scrollBottom: () => {},
	addMessage: () => {},
	savePostAction: () => { calls.push( 'save' ); return Promise.resolve( true ); },
	previewPostAction: () => { calls.push( 'preview' ); return Promise.resolve(); },
	leavePage: () => calls.push( 'leave' )
} );

for ( const blocks of [ [ 'missing' ], [ 'ok', 'missing' ], [ 'ok' ] ] ) {
	calls.length = 0;
	const operations = blocks.map( block => ( { op: 'remove', block } ) );
	const card = { tool: 'save_post' };
	chat.handleActions( [ { type: 'edit_content', post_id: 1, operations }, { type: 'save_post' }, { type: 'preview_post' } ], [ { action: card } ] );
	assert.equal( !! card.editFailed, blocks.includes( 'missing' ) );
	assert.deepEqual( calls, blocks.includes( 'missing' ) ? blocks.length === 1 ? [] : [ 'edit' ] : [ 'edit', 'save' ] );
}

const storage = load( 'public-chat', [ 'readJson', 'writeJson', 'trackVisit' ], {
	window: { location: { pathname: '/' } },
	document: { title: 'Test' },
	cfg: { attribution: { days: 0 } },
	visit: null, landing: { params: {}, at: '2026-01-01' },
	VISIT_KEY: 'visit', FIRST_KEY: 'first', MAX_PAGES: 10,
	mayPersist: () => false, hasConsent: () => true
} );
Object.defineProperty( storage.window, 'sessionStorage', { configurable: true, get() { throw new Error( 'Blocked' ); } } );
storage.trackVisit();
assert.equal( storage.visit.pages.length, 1 );
Object.defineProperty( storage.window, 'sessionStorage', { value: { getItem: () => '{"first":{},"last":{},"pages":"bad"}' } } );
storage.trackVisit();
assert.equal( storage.visit.pages[0].path, '/' );
console.log( 'Editor and browser storage regressions passed.' );

const listeners = {};
const sendLabel = { value: '  Ask us  ', placeholder: 'Send' };
const attach = {};
const toggle = { classList: { toggle: () => {} }, querySelector: () => ( {} ) };
const send = { getAttribute: () => 'public_chat_send_label' };
const images = { checked: false };
const form = {
	elements: {
		'wp_cortex_settings[public_chat_send_label]': sendLabel,
		'wp_cortex_settings[public_chat_images]': images,
		'wp_cortex_settings[public_chat_attach_icon]': { checked: true }
	},
	addEventListener: ( name, handler ) => { listeners[ name ] = handler; }
};
const preview = {
	closest: () => form,
	classList: toggle.classList,
	dataset: { imagesSupported: '1' },
	querySelector: selector => selector.endsWith( '-attach' ) ? attach : toggle,
	querySelectorAll: () => [ send ]
};
load( 'settings', [ 'initChatPreview' ], { document: { getElementById: () => preview } } ).initChatPreview();
assert.equal( send.textContent, 'Ask us' );
assert.equal( attach.hidden, true );
sendLabel.value = ' ';
listeners.input();
assert.equal( send.textContent, 'Send' );
images.checked = true;
listeners.change();
assert.equal( attach.hidden, false );
console.log( 'Visitor chat preview regressions passed.' );

// Cart checks use two configurations with the same product ID and different line keys.
const cart = load( 'public-commerce', [ 'validQuantity', 'verified', 'snapshot', 'plainForm', 'choices', 'optionMatch' ], { text: value => value.trim() } );
const limits = { minimum: 2, maximum: 8, multiple_of: 2, editable: true };
for ( const quantity of [ 0, 1, 3, 4.5, 10, '4' ] ) {
	assert.equal( cart.validQuantity( quantity, limits ), false );
}
assert.ok( cart.validQuantity( 4, limits ) );
assert.ok( ! cart.validQuantity( 4, { ...limits, editable: false } ) );
const line = ( key, quantity ) => ( { id: 8, key, quantity, item_data: [], variation: [] } );
const original = { items: [ line( 'black', 2 ), line( 'blue', 2 ) ] };
const black = { ...line( 'black', 2 ), item_data: [ { value: 'Black (F5) ' }, { value: 'Secret', hidden: true } ] };
const blue = { ...line( 'blue', 2 ), variation: [ { value: 'Blue' } ] };
assert.equal( cart.optionMatch( [ blue, black ], 'black' ), black );
assert.equal( cart.optionMatch( [ black, blue ], 'F5' ), black );
assert.equal( cart.optionMatch( [ black, blue ], 'BLUE' ), blue );
for ( const choice of [ undefined, 'Secret', 'Red', 'Bl' ] ) {
	assert.equal( cart.optionMatch( [ black, blue ], choice ), null );
}
assert.equal( cart.optionMatch( [ black, { ...black, key: 'other' } ], 'black' ), null );
assert.equal( cart.optionMatch( [ black, { ...blue, id: 9 } ], 'black' ), null );
assert.equal( cart.optionMatch( [ { ...blue, variation: [ { value: 'Dark blue' } ] } ], 'blue' ), null );

const shopper = { role: 'user', text: 'Remove one' };
const replies = new WeakMap();
const widget = load( 'public-chat', [ 'history' ], { state: { items: [ shopper ] }, cartReplies: replies, MAX_HISTORY: 2 } );
replies.set( shopper, 'Canceled.' );
assert.equal( widget.history()[ 1 ].text, 'Canceled.' );
assert.equal( widget.history()[ 1 ].role, 'assistant' );
assert.deepEqual( Object.keys( shopper ), [ 'role', 'text' ] );
widget.state.items.push( { role: 'user', text: 'How much?' } );
assert.equal( widget.history().length, 2 );
assert.equal( widget.history()[ 0 ].text, 'Canceled.' );
widget.state.items = [ { ...shopper } ];
assert.equal( widget.history().length, 1 );

const update = { name: 'update_cart_quantity', quantity: 3 };
assert.ok( cart.verified( original, { items: [ line( 'blue', 2 ), line( 'black', 3 ) ] }, update, 'black' ) );
assert.ok( ! cart.verified( original, { items: [ line( 'blue', 3 ), line( 'black', 2 ) ] }, update, 'black' ) );
assert.ok( cart.verified( original, { items: [ line( 'blue', 2 ) ] }, { name: 'remove_cart_item' }, 'black' ) );
assert.ok( ! cart.verified( original, original, { name: 'clear_cart' } ) );
const oneLine = { items: [ line( 'plain', 2 ) ] };
const increment = { name: 'add_to_cart', id: 8, quantity: 2 };
assert.ok( cart.verified( oneLine, { items: [ line( 'plain', 4 ) ] }, increment ) );
assert.ok( ! cart.verified( oneLine, { items: [ line( 'plain', 6 ) ] }, increment ) );
cart.optionLabels = item => item.item_data.map( field => field.value );
cart.lineLabel = item => item.key;
const edit = { name: 'edit_cart_item' };
const configured = { id: 8, quantity: 2, unit: 300, prices: { currency_code: 'USD' }, labels: [ 'Urban' ] };
const urban = quantity => ( { ...line( 'urban', quantity ), item_data: [ { value: 'Urban' } ], totals: { currency_code: 'USD', line_subtotal: 300 * quantity } } );
const two = { items: [ line( 'black', 2 ), urban( 2 ) ] };
assert.ok( cart.verified( oneLine, { items: [ urban( 2 ) ] }, edit, 'plain', configured ) );
assert.ok( cart.verified( two, { items: [ urban( 4 ) ] }, edit, 'black', configured ) );
assert.ok( ! cart.verified( two, { items: [] }, edit, 'black', configured ) );
assert.ok( ! cart.verified( two, { items: [ urban( 4 ) ] }, { ...edit, split: true }, 'black', configured ) );
assert.ok( cart.verified( two, { items: [ line( 'black', 2 ), urban( 4 ) ] }, { ...edit, split: true }, 'black', configured ) );
const discounted = { ...two, coupons: [ { code: 'save' } ] };
assert.notEqual( cart.snapshot( discounted ), cart.snapshot( two ) );
assert.ok( cart.verified( two, discounted, { name: 'apply_coupon' }, null, null, 'SAVE' ) );
assert.ok( ! cart.verified( two, discounted, { name: 'remove_coupon' }, null, null, 'save' ) );
assert.ok( cart.verified( discounted, { coupons: [] }, { name: 'remove_coupon' }, null, null, 'save' ) );
const shipping = { package_id: 1, rate_id: 'pickup' };
const packages = country => ( { ...two, shipping_rates: [ 0, 1 ].map( package_id => ( {
	package_id, destination: { country }, shipping_rates: [ { rate_id: 'pickup', selected: package_id === 1 } ]
} ) ) } );
assert.notEqual( cart.snapshot( packages( 'RS' ) ), cart.snapshot( packages( 'DE' ) ) );
assert.ok( cart.verified( two, packages( 'RS' ), {}, null, null, null, shipping ) );
assert.ok( ! cart.verified( two, packages( 'RS' ), {}, null, null, null, { ...shipping, package_id: 0 } ) );
assert.ok( ! cart.verified( two, packages( 'RS' ), {}, null, null, null, { ...shipping, rate_id: 'old' } ) );
const fields = [ { type: 'number', name: 'quantity' }, { type: 'hidden', name: 'tcaddtocart' } ];
const submit = { closest: () => ( { querySelectorAll: () => [ submit, ...fields ] } ) };
const cartForm = { querySelectorAll: () => [ submit ] };
assert.ok( cart.plainForm( cartForm, 8 ) );
fields.push( { name: 'tmcp_select_0', type: 'select-one' } );
assert.ok( ! cart.plainForm( cartForm, 8 ) );
console.log( 'Visitor cart regressions passed.' );

// Active option matching is independent of the cart and must never guess a shade.
const formTools = load( 'public-product', [ 'normalize', 'matches', 'resolve', 'splitChoices', 'selected', 'applyChecks' ], {} );
const swatches = { options: [ { label: 'Bež (U1)' }, { label: 'Bež (U2)' } ] };
const materials = { select: {}, options: [ { label: 'Štof Urban' } ] };
assert.deepEqual( Array.from( formTools.splitChoices( [ materials ], [ 'Urban U1' ] ) ), [ 'Urban', 'U1' ] );
assert.ok( formTools.matches( 'Bež (U1)', 'Bež U1' ) );
assert.equal( formTools.resolve( [ swatches ], 'bez' ), null );
assert.equal( formTools.resolve( [ swatches ], 'U1' ).option, swatches.options[ 0 ] );
assert.equal( formTools.resolve( [ materials, swatches ], 'urban' ).option, materials.options[ 0 ] );
assert.equal( formTools.resolve( [ materials, swatches ], 'U' ), null );
assert.ok( formTools.matches( 'Svetlo plava C11', 'C11' ) );
assert.ok( ! formTools.matches( 'Svetlo plava C11', 'plava' ) );
const checks = {
	min: 1, max: 2,
	options: [ 'A', 'B', 'C' ].map( label => ( {
		label, selected: label === 'A', node: { checked: label === 'A', click() { this.checked = ! this.checked; } }
	} ) )
};
assert.throws( () => formTools.applyChecks( checks, [] ) );
assert.throws( () => formTools.applyChecks( checks, [ 'A', 'B', 'C' ] ) );
formTools.applyChecks( checks, [ 'B', 'C' ] );
assert.deepEqual( checks.options.map( choice => choice.node.checked ), [ false, true, true ] );
console.log( 'Product configuration regressions passed.' );
