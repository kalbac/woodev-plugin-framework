/**
 * The in-page half of `helpers.js` → `settle()`: true once the checkout has carried no `.blockOverlay` for `quietMs` WITHOUT
 * A BREAK. Looking once and then sleeping is not enough: WooCommerce starts `update_checkout` on a timer, so a look taken
 * right after a click can come before the overlay, and the sleep then ends in the middle of the recalculation (#1823).
 *
 * Serialised into the page by `page.waitForFunction()`, so it must not use anything from this module's scope.
 *
 * @param {{ key: string, quietMs: number }} options `key`: a `window` property unique to this wait.
 * @returns {boolean}
 */
function checkoutHasBeenQuiet( { key, quietMs } ) {
	if ( document.querySelector( '.blockOverlay' ) ) {
		delete window[ key ];

		return false;
	}

	window[ key ] = window[ key ] || window.performance.now();

	return window.performance.now() - window[ key ] >= quietMs;
}

module.exports = { checkoutHasBeenQuiet };
