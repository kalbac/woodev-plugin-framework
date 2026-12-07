/**
 * The «Этикетка» button of the order screen: a label file is downloaded by the script itself, a page of stickers is offered as a
 * link the merchant opens.
 */

const path = require( 'node:path' );

const SCRIPT = path.join( __dirname, '../../woodev/marketplace/assets/js/admin/order-label.js' );

const BUTTON = `
	<span class="woodev-mp-label-wrap">
		<button type="button" class="button woodev-mp-label" aria-disabled="false" data-url="https://x.test/records" data-account="3"
			data-row="3:700" data-nonce="n" data-preparing="Preparing" data-waiting="Waiting" data-failed="No answer"
			data-open="Open the stickers" data-foreign="Replaced (HTTP %d)">Label</button>
		<span class="woodev-mp-label__status" role="status"></span>
	</span>`;

/** Lets the promises of the fake `fetch` settle. */
function settle() {
	return new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
}

/**
 * Loads the script over a fresh button whose first activity read says nothing is in the making.
 *
 * @param {Object} download The `download` of the label action's answer.
 */
async function click( download ) {
	document.body.innerHTML = BUTTON;
	global.fetch = jest.fn( ( url ) =>
		Promise.resolve( {
			ok: true,
			json: () => Promise.resolve( url.endsWith( '/activity' ) ? { rows: [] } : { download } ),
		} )
	);

	jest.isolateModules( () => require( SCRIPT ) );
	await settle();

	document.querySelector( '.woodev-mp-label' ).click();
	await settle();
}

const status = () => document.querySelector( '.woodev-mp-label__status' );

describe( 'order label button', () => {
	let clicked;

	beforeEach( () => {
		clicked = [];
		jest.spyOn( window.HTMLAnchorElement.prototype, 'click' ).mockImplementation( function () {
			clicked.push( this.getAttribute( 'href' ) );
		} );
	} );

	afterEach( () => jest.restoreAllMocks() );

	test( 'a label file is downloaded at once', async () => {
		await click( { url: '/wp-admin/admin-post.php?document_id=1', filename: '', origins: [] } );

		expect( clicked ).toEqual( [ '/wp-admin/admin-post.php?document_id=1' ] );
		expect( status().querySelector( 'a' ) ).toBeNull();
	} );

	test( 'a page of stickers is offered as a link that opens in a new tab', async () => {
		await click( { url: '/wp-admin/admin-post.php?document_id=2', filename: '', origins: [], open: true } );

		const link = status().querySelector( 'a' );

		expect( clicked ).toEqual( [] );
		expect( link.getAttribute( 'href' ) ).toBe( '/wp-admin/admin-post.php?document_id=2' );
		expect( link.target ).toBe( '_blank' );
		expect( link.textContent ).toBe( 'Open the stickers' );
	} );

	test.each( [
		[ 'a page of its own', 502, () => Promise.reject( new SyntaxError( 'Unexpected token <' ) ) ],
		[ 'a JSON body without a message', 403, () => Promise.resolve( { error: 'blocked' } ) ],
	] )( 'names the HTTP status of an answer replaced by %s', async ( name, code, json ) => {
		document.body.innerHTML = BUTTON;
		global.fetch = jest.fn( ( url ) =>
			Promise.resolve(
				url.endsWith( '/activity' )
					? { ok: true, status: 200, json: () => Promise.resolve( { rows: [] } ) }
					: { ok: false, status: code, json }
			)
		);

		jest.isolateModules( () => require( SCRIPT ) );
		await settle();
		document.querySelector( '.woodev-mp-label' ).click();
		await settle();

		expect( status().textContent ).toBe( `Replaced (HTTP ${ code })` );
	} );

	test( 'a page on another site is not offered', async () => {
		await click( { url: 'https://evil.test/x', filename: '', origins: [ 'https://x.test' ], open: true } );

		expect( status().querySelector( 'a' ) ).toBeNull();
		expect( status().textContent ).toBe( 'No answer' );
	} );

	test( 'a refusal that came after the page was drawn shows its sentence and nothing is waited for', async () => {
		document.body.innerHTML = BUTTON;
		global.fetch = jest.fn( ( url ) =>
			Promise.resolve( {
				ok: true,
				json: () =>
					Promise.resolve(
						url.endsWith( '/activity' )
							? { rows: [] }
							: { status: 'failed', groups: [ { kind: 'skipped', reason: 'Fill in the declaration.' } ] }
					),
			} )
		);

		jest.isolateModules( () => require( SCRIPT ) );
		await settle();
		document.querySelector( '.woodev-mp-label' ).click();
		await settle();

		expect( status().textContent ).toBe( 'Fill in the declaration.' );
		expect( document.querySelector( '.woodev-mp-label' ).getAttribute( 'aria-disabled' ) ).toBe( 'false' );
		expect( global.fetch.mock.calls.filter( ( [ url ] ) => url.endsWith( '/actions/label' ) ) ).toHaveLength( 1 );
	} );

	test( 'a request refused because the label is already being made waits for it', async () => {
		document.body.innerHTML = BUTTON;
		let made = false;
		global.fetch = jest.fn( ( url ) => {
			let answer = { status: 'failed', groups: [ { kind: 'skipped', reason: 'Already being made.' } ] };

			if ( url.endsWith( '/activity' ) ) {
				answer = { rows: made ? [ { activity: { blocked_actions: [ 'label' ], processes: [] } } ] : [] };
			} else {
				made = true;
			}

			return Promise.resolve( { ok: true, json: () => Promise.resolve( answer ) } );
		} );

		jest.isolateModules( () => require( SCRIPT ) );
		await settle();
		document.querySelector( '.woodev-mp-label' ).click();
		await settle();

		expect( status().textContent ).toBe( 'Preparing' );
	} );

	/**
	 * A fake table: the activity says «being made» while `state.blocked`; the label action answers with `state.answer()`.
	 *
	 * @param {Object} state The table's state, changed by the test.
	 */
	function table( state ) {
		global.fetch = jest.fn( ( url ) => {
			const answer = url.endsWith( '/activity' )
				? { rows: [ { activity: { blocked_actions: state.blocked ? [ 'label' ] : [], processes: [] } } ] }
				: state.answer();

			return Promise.resolve( { ok: true, json: () => Promise.resolve( answer ) } );
		} );
	}

	const requests = () => global.fetch.mock.calls.filter( ( [ url ] ) => url.endsWith( '/actions/label' ) );

	test( 'a wait that began when the page opened never asks for a label: it turns the button on', async () => {
		jest.useFakeTimers();
		document.body.innerHTML = BUTTON;
		const state = { blocked: true, answer: () => ( { status: 'queued' } ) };
		table( state );

		jest.isolateModules( () => require( SCRIPT ) );
		await jest.advanceTimersByTimeAsync( 0 );
		expect( status().textContent ).toBe( 'Preparing' );

		state.blocked = false;
		await jest.advanceTimersByTimeAsync( 3000 );

		expect( requests() ).toHaveLength( 0 );
		expect( status().textContent ).toBe( '' );
		expect( document.querySelector( '.woodev-mp-label' ).getAttribute( 'aria-disabled' ) ).toBe( 'false' );
		jest.useRealTimers();
	} );

	test( 'a click that met a batch asks for the own label once the batch is done and waits for it too', async () => {
		jest.useFakeTimers();
		document.body.innerHTML = BUTTON;
		const answers = [
			{ status: 'failed', groups: [ { kind: 'skipped', reason: 'Already being made.' } ] },
			{ status: 'queued' },
			{ download: { url: '/wp-admin/admin-post.php?document_id=9', filename: '', origins: [] } },
		];
		const state = { blocked: false, answer: () => answers.shift() };
		table( state );

		jest.isolateModules( () => require( SCRIPT ) );
		await jest.advanceTimersByTimeAsync( 0 );

		state.blocked = true; // The batch is being made when the merchant clicks.
		document.querySelector( '.woodev-mp-label' ).click();
		await jest.advanceTimersByTimeAsync( 0 );
		expect( status().textContent ).toBe( 'Preparing' );

		state.blocked = false; // The batch is done: the own label is asked for and queued.
		await jest.advanceTimersByTimeAsync( 3000 );
		expect( requests() ).toHaveLength( 2 );

		state.blocked = true;
		await jest.advanceTimersByTimeAsync( 0 );
		expect( status().textContent ).toBe( 'Preparing' );

		state.blocked = false; // The own label is ready.
		await jest.advanceTimersByTimeAsync( 3000 );

		expect( requests() ).toHaveLength( 3 );
		expect( clicked ).toEqual( [ '/wp-admin/admin-post.php?document_id=9' ] );
		expect( document.querySelector( '.woodev-mp-label' ).getAttribute( 'aria-disabled' ) ).toBe( 'false' );
		jest.useRealTimers();
	} );
} );
