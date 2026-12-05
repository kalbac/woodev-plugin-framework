/**
 * The notice of the marketplace's bulk actions in the variation panel of the product edit screen.
 *
 * WooCommerce's own script runs a bulk action by AJAX and then reloads the variations; it draws nothing for an action it does not
 * know. The server answers an action of ours with a marked comment carrying the notice (tone, text, optional link). This script
 * reads it and draws a WooCommerce-style inline notice above the variations. Nothing else of WooCommerce's flow is touched.
 */
( function ( $ ) {
	'use strict';

	var MARK = /<!--woodev-bulk:([\s\S]*?)-->/;
	// The server's tones, drawn with WordPress' own notice classes: done is informational, nothing changed a warning.
	var TONES = { success: 'info', warning: 'warning', error: 'error' };
	var ROW = 'woodev-mp-variation-notice';
	// The whole body of WordPress's own refusal in `admin-ajax.php`, by its HTTP status: 400 is nobody to handle the request
	// (a signed-out session), 403 a refused nonce. The same body with another status is not WordPress's.
	var BARE_REFUSALS = { 400: '0', 403: '-1' };

	/**
	 * Finds the marketplace whose action the request was: one entry of `woodevMarketplaceVariationBulk` per plugin.
	 *
	 * @param {Object} settings The AJAX settings of the request.
	 * @return {Object|null} The entry, or null for any other request.
	 */
	function configOf( settings ) {
		var data = settings && typeof settings.data === 'string' ? settings.data : '';
		var all = window.woodevMarketplaceVariationBulk || [];
		var i;

		if ( -1 === data.indexOf( 'action=woocommerce_bulk_edit_variations' ) ) {
			return null;
		}

		for ( i = 0; i < all.length; i++ ) {
			if ( -1 !== data.indexOf( 'bulk_action=' + all[ i ].prefix ) ) {
				return all[ i ];
			}
		}

		return null;
	}

	/**
	 * Draws the notice, replacing the one of the previous action.
	 *
	 * @param {string} tone `success`, `warning` or `error`.
	 * @param {string} text The sentence.
	 * @param {string} url  Where the progress is seen, or ''.
	 * @param {string} link The text of the link.
	 */
	function show( tone, text, url, link ) {
		var $host = $( '#variable_product_options_inner' );
		var $notice = $( '<div class="notice inline is-dismissible"><p></p></div>' ).addClass( ROW + ' notice-' + ( TONES[ tone ] || 'warning' ) );
		var $dismiss = $( '<button type="button" class="notice-dismiss"><span class="screen-reader-text"></span></button>' );

		$host = $host.length ? $host : $( '#variable_product_options' );
		$( '.' + ROW ).remove();
		$notice.find( 'p' ).text( text );

		if ( url && link ) {
			$notice.find( 'p' ).append( ' ' ).append( $( '<a></a>' ).attr( 'href', url ).text( link ) );
		}

		$dismiss.find( 'span' ).text( dismissText() );
		$notice.append( $dismiss );
		$host.prepend( $notice );
	}

	/**
	 * The screen-reader text of the dismiss button, from the first marketplace entry (WordPress' own sentence).
	 *
	 * @return {string}
	 */
	function dismissText() {
		var all = window.woodevMarketplaceVariationBulk || [];

		return ( all[ 0 ] && all[ 0 ].dismiss ) || '';
	}

	// WooCommerce removes a dismissed notice of its panel by itself; this keeps ours dismissible where its script is not there.
	$( document ).on( 'click', '.' + ROW + ' .notice-dismiss', function () {
		$( this ).closest( '.' + ROW ).remove();
	} );

	$( document ).on( 'ajaxSuccess', function ( event, xhr, settings ) {
		var found;
		var notice;

		if ( ! configOf( settings ) ) {
			return;
		}

		found = MARK.exec( ( xhr && xhr.responseText ) || '' );

		try {
			notice = found ? JSON.parse( found[ 1 ] ) : null;
		} catch ( e ) {
			notice = null;
		}

		if ( notice && notice.text ) {
			show( notice.tone, notice.text, notice.url, notice.link );
		}
	} );

	/**
	 * The sentence of a failed bulk request, which carried no notice of ours: a stale session for WordPress's bare refusal;
	 * the status of any other answer, because it was replaced on the way; or that the page did not answer at all.
	 *
	 * @param {Object} config The entry of the marketplace the request belongs to.
	 * @param {Object} xhr    The failed request.
	 * @return {string}
	 */
	function failureText( config, xhr ) {
		if ( String( xhr.responseText ).trim() === BARE_REFUSALS[ xhr.status ] ) {
			return config.stale;
		}

		return xhr.status ? config.foreign.replace( '%d', xhr.status ) : config.failed;
	}

	$( document ).on( 'ajaxError', function ( event, xhr, settings ) {
		var config = configOf( settings );

		if ( config ) {
			show( 'error', failureText( config, xhr ), '', '' );
		}
	} );
}( window.jQuery ) );
