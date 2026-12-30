/**
 * The variation panel's marketplace bulk actions: the server answers with a marked comment, the script draws a
 * WooCommerce-style notice above the variations — and leaves every other bulk request alone.
 */

const path = require( 'node:path' );

const SCRIPT = path.join( __dirname, '../../woodev/marketplace/assets/js/admin/variation-bulk.js' );
const PREFIX = 'woodev_fake_bulk_';

global.jQuery = require( 'jquery' );
global.$ = global.jQuery;
window.jQuery = global.jQuery;
window.woodevMarketplaceVariationBulk = [ { prefix: PREFIX, failed: 'The page did not answer.', foreign: 'Replaced (HTTP %d)', stale: 'Stale', dismiss: 'Dismiss this notice.' } ];

// The script attaches its handlers to `document` once, when it loads.
require( SCRIPT );

/**
 * Fires the global AJAX event WooCommerce's request would, the way jQuery does after `$.ajax()`.
 *
 * @param {string} event        `ajaxSuccess` or `ajaxError`.
 * @param {string} bulkAction   The `bulk_action` the request carried.
 * @param {string} responseText The response body.
 */
function fire( event, bulkAction, responseText, status = 0 ) {
	const data = 'action=woocommerce_bulk_edit_variations&security=x&product_id=7&bulk_action=' + bulkAction;

	$( document ).trigger( event, [ { responseText, status }, { data } ] );
}

function comment( notice ) {
	return '<!--woodev-bulk:' + JSON.stringify( notice ) + '-->';
}

beforeEach( () => {
	document.body.innerHTML = '<div id="variable_product_options"><div id="variable_product_options_inner"><div class="toolbar"></div></div></div>';
} );

describe( 'variation bulk notice', () => {
	test( 'a marketplace action draws the notice first in the variation panel, with the progress link', () => {
		fire(
			'ajaxSuccess',
			PREFIX + '1_export',
			comment( { tone: 'success', text: 'Принято в работу: 3 товара.', url: 'https://x.test/products', link: 'Открыть «Товары»' } )
		);

		const notice = document.querySelector( '#variable_product_options_inner > .woodev-mp-variation-notice' );

		expect( notice ).not.toBeNull();
		expect( notice.classList.contains( 'notice' ) ).toBe( true );
		expect( notice.classList.contains( 'inline' ) ).toBe( true );
		expect( notice.classList.contains( 'notice-info' ) ).toBe( true );
		expect( notice.classList.contains( 'is-dismissible' ) ).toBe( true );
		expect( notice.previousElementSibling ).toBeNull();
		expect( notice.querySelector( 'p' ).textContent ).toBe( 'Принято в работу: 3 товара. Открыть «Товары»' );
		expect( notice.querySelector( 'button.notice-dismiss .screen-reader-text' ).textContent ).toBe( 'Dismiss this notice.' );
		expect( notice.querySelector( 'a' ).getAttribute( 'href' ) ).toBe( 'https://x.test/products' );
	} );

	test( 'a second action replaces the first notice instead of stacking', () => {
		fire( 'ajaxSuccess', PREFIX + '1_export', comment( { tone: 'success', text: 'First', url: '', link: '' } ) );
		fire( 'ajaxSuccess', PREFIX + '1_detach', comment( { tone: 'warning', text: 'Second', url: '', link: '' } ) );

		const notices = document.querySelectorAll( '.woodev-mp-variation-notice' );

		expect( notices ).toHaveLength( 1 );
		expect( notices[ 0 ].querySelector( 'p' ).textContent ).toBe( 'Second' );
		expect( notices[ 0 ].classList.contains( 'notice-warning' ) ).toBe( true );
		expect( notices[ 0 ].querySelector( 'a' ) ).toBeNull();
	} );

	test( 'the text is plain text, never markup', () => {
		fire( 'ajaxSuccess', PREFIX + '1_export', comment( { tone: 'error', text: '<img src=x onerror=alert(1)>', url: '', link: '' } ) );

		const notice = document.querySelector( '.woodev-mp-variation-notice' );

		expect( notice.querySelector( 'img' ) ).toBeNull();
		expect( notice.querySelector( 'p' ).textContent ).toBe( '<img src=x onerror=alert(1)>' );
	} );

	test( 'an unknown tone is drawn as a warning', () => {
		fire( 'ajaxSuccess', PREFIX + '1_export', comment( { tone: 'bogus', text: 'Text', url: '', link: '' } ) );

		expect( document.querySelector( '.notice-warning' ) ).not.toBeNull();
	} );

	test( 'WooCommerce\'s own bulk actions and other requests draw nothing', () => {
		fire( 'ajaxSuccess', 'variable_regular_price', comment( { tone: 'success', text: 'No', url: '', link: '' } ) );
		fire( 'ajaxSuccess', 'woodev_other_bulk_1_export', comment( { tone: 'success', text: 'No', url: '', link: '' } ) );
		$( document ).trigger( 'ajaxSuccess', [ { responseText: comment( { text: 'No' } ) }, { data: 'action=something_else&bulk_action=' + PREFIX + '1_export' } ] );
		$( document ).trigger( 'ajaxSuccess', [ { responseText: '' }, { data: undefined } ] );

		expect( document.querySelector( '.woodev-mp-variation-notice' ) ).toBeNull();
	} );

	test( 'a response without the comment, or with a broken one, draws nothing', () => {
		fire( 'ajaxSuccess', PREFIX + '1_export', '' );
		fire( 'ajaxSuccess', PREFIX + '1_export', '<!--woodev-bulk:{broken-->' );

		expect( document.querySelector( '.woodev-mp-variation-notice' ) ).toBeNull();
	} );

	test( 'a request that failed says so, for our action only', () => {
		fire( 'ajaxError', 'variable_regular_price', '' );

		expect( document.querySelector( '.woodev-mp-variation-notice' ) ).toBeNull();

		fire( 'ajaxError', PREFIX + '1_export', '' );

		const notice = document.querySelector( '.woodev-mp-variation-notice' );

		expect( notice.classList.contains( 'notice-error' ) ).toBe( true );
		expect( notice.querySelector( 'p' ).textContent ).toBe( 'The page did not answer.' );
	} );

	test( 'a failed request that was answered names the HTTP status', () => {
		fire( 'ajaxError', PREFIX + '1_export', '<html></html>', 503 );

		expect( document.querySelector( '.woodev-mp-variation-notice p' ).textContent ).toBe( 'Replaced (HTTP 503)' );
	} );

	test.each( [
		[ 'a signed-out session', '0', 400 ],
		[ 'an expired nonce', '-1', 403 ],
	] )( 'asks to reload on the bare WordPress refusal of %s', ( name, body, status ) => {
		fire( 'ajaxError', PREFIX + '1_export', body, status );

		expect( document.querySelector( '.woodev-mp-variation-notice p' ).textContent ).toBe( 'Stale' );
	} );

	test.each( [
		[ '0', 503 ],
		[ '-1', 502 ],
	] )( 'names the status of a bare %s that WordPress does not send with %i', ( body, status ) => {
		fire( 'ajaxError', PREFIX + '1_export', body, status );

		expect( document.querySelector( '.woodev-mp-variation-notice p' ).textContent ).toBe( `Replaced (HTTP ${ status })` );
	} );

	test( 'the dismiss button removes the notice', () => {
		fire( 'ajaxSuccess', PREFIX + '1_export', comment( { tone: 'warning', text: 'Nothing changed', url: '', link: '' } ) );

		expect( document.querySelector( '.notice-warning' ) ).not.toBeNull();

		document.querySelector( '.woodev-mp-variation-notice .notice-dismiss' ).click();

		expect( document.querySelector( '.woodev-mp-variation-notice' ) ).toBeNull();
	} );
} );

describe( 'native variation takeover', () => {
	beforeAll( () => new Promise( ( resolve ) => $( resolve ) ) );

	test.each( [ false, true ] )( 'gates the native action with or without a Go button (%s)', async ( hasGo ) => {
		const exportValue = PREFIX + '1_export';
		const otherValue = 'woodev_plain_bulk_2_export';
		const nativeValue = 'toggle_enabled';
		const preview = 'woodev_fake_variations_takeover';
		document.body.innerHTML = `
			<div id="variable_product_options" class="wc-metaboxes-wrapper">
				<select class="variation_actions">
					<option value="bulk_actions">Bulk actions</option>
					<option value="${ exportValue }">Takeover export</option>
					<option value="${ otherValue }">Opted-out export</option>
					<option value="${ nativeValue }">Native action</option>
				</select>
				${ hasGo ? '<a class="do_variation_action">Go</a>' : '' }
			</div>
		`;
		const $select = $( 'select.variation_actions' );
		const $control = hasGo ? $( 'a.do_variation_action' ) : $select;
		const event = hasGo ? 'click' : 'change';
		const go = ( value ) => {
			$select.val( value );
			$control.trigger( event );
		};
		const sent = jest.fn();
		const xhr = {};
		$control.on( event, () => {
			const value = $select.val();
			if ( null !== $select.triggerHandler( value + '_ajax_data', [ {} ] ) ) {
				sent( value );
				$( document ).trigger( 'ajaxSend', [ xhr, { data: 'action=woocommerce_bulk_edit_variations&bulk_action=' + value } ] );
			}
			if ( ! hasGo ) {
				$select.val( 'bulk_actions' );
			}
		} );

		window.woocommerce_admin_meta_boxes_variations = { ajax_url: '/wp-admin/admin-ajax.php', post_id: 7, bulk_edit_variations_nonce: 'nonce' };
		const originalConfig = window.woodevMarketplaceVariationBulk;
		window.woodevMarketplaceVariationBulk = [ { ...originalConfig[ 0 ], preview }, { prefix: 'woodev_plain_bulk_' } ];
		const confirm = jest.spyOn( window, 'confirm' );
		const post = jest.spyOn( $, 'post' );
		let answer;
		post.mockImplementation( () => {
			answer = $.Deferred();
			return answer.promise();
		} );

		try {
			jest.isolateModules( () => require( SCRIPT ) );
			await new Promise( ( resolve ) => $( resolve ) );

			go( exportValue );
			go( exportValue );
			expect( sent ).not.toHaveBeenCalled();
			expect( post ).toHaveBeenCalledTimes( 1 );
			expect( post.mock.calls[ 0 ][ 1 ] ).toEqual( { action: preview, security: 'nonce', product_id: 7, bulk_action: exportValue } );
			confirm.mockReturnValueOnce( false );
			answer.resolve( { success: true, data: { message: 'Take over listing', blocked: false } } );
			expect( confirm ).toHaveBeenCalledWith( 'Take over listing' );
			expect( sent ).not.toHaveBeenCalled();

			go( exportValue );
			answer.resolve( { success: true, data: { message: 'Admission refused', blocked: true } } );
			expect( document.querySelector( '.notice-error p' ).textContent ).toBe( 'Admission refused' );
			expect( sent ).not.toHaveBeenCalled();

			go( exportValue );
			confirm.mockReturnValueOnce( true );
			answer.resolve( { success: true, data: { message: 'Take over listing', blocked: false } } );
			go( exportValue );
			expect( sent.mock.calls ).toEqual( [ [ exportValue ] ] );
			expect( post ).toHaveBeenCalledTimes( 3 );
			$( document ).trigger( 'ajaxComplete', [ xhr ] );

			go( exportValue );
			answer.resolve( { success: true } );
			go( otherValue );
			go( nativeValue );
			expect( sent.mock.calls ).toEqual( [ [ exportValue ], [ exportValue ], [ otherValue ], [ nativeValue ] ] );
			expect( post ).toHaveBeenCalledTimes( 4 );
			expect( confirm ).toHaveBeenCalledTimes( 2 );
		} finally {
			confirm.mockRestore();
			post.mockRestore();
			window.woodevMarketplaceVariationBulk = originalConfig;
			delete window.woocommerce_admin_meta_boxes_variations;
		}
	} );
} );
