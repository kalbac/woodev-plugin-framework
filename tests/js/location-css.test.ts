/**
 * The suggestion listbox hangs from WooCommerce's inline field wrapper: jsdom has no layout, so the rule that makes
 * it a block box is read from the file. With a block-level input an inline wrapper gives Firefox a zero-width
 * containing block, and the suggestions disappear (issue #2116).
 *
 * @see woodev/shipping-method/assets/css/frontend/location.css
 */

import { readFileSync } from 'fs';
import { join } from 'path';

const css = readFileSync(
	join( __dirname, '../../woodev/shipping-method/assets/css/frontend/location.css' ),
	'utf8'
).replace( /\/\*[\s\S]*?\*\//g, '' );

/** Selector => declarations of every flat rule in the stylesheet, at-rule preludes left out. */
const rules = [ ...css.matchAll( /([^{}]+)\{([^{}]*)\}/g ) ].map( ( [ , selector, body ] ) => ( {
	selector: selector.trim(),
	body,
} ) );

describe( 'the location listbox stylesheet', () => {
	test( 'a wrapper that holds a listbox is a block box, at zero specificity so a theme display still wins', () => {
		const wrapper = rules.find(
			( { selector } ) => selector === ':where( .woocommerce-input-wrapper:has( > .woodev-location-listbox ) )'
		);

		expect( wrapper?.body.trim() ).toBe( 'display: block;' );
	} );

	test( 'no other rule changes the display of a wrapper, so fields without suggestions keep their layout', () => {
		const touching = rules.filter(
			( { selector, body } ) =>
				/(\.woocommerce-input-wrapper|\.woodev-location-listbox \))\s*\)?$/.test( selector ) &&
				/(^|[;\s])display\s*:/.test( body )
		);

		expect( touching ).toHaveLength( 1 );
	} );
} );
