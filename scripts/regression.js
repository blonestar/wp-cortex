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
