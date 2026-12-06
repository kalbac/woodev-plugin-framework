<?php
/**
 * What the marketplace's cards go on doing after their link is taken off.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Shared;

defined( 'ABSPATH' ) || exit;

/**
 * An optional capability of the adapter. Every confirmation that takes a card's link off warns that the stock stays on the
 * marketplace and the card keeps selling ({@see Detach_Warning_Text}). With this interface the adapter says it in its own words,
 * for a marketplace where the sentence of the framework is not exact.
 *
 * @since 2.1.44
 */
interface Detach_Warning {
	/**
	 * Words the warning of taking a link off.
	 *
	 * @since 2.1.44
	 *
	 * @return string Whole sentences, shown to the merchant; an empty string keeps the framework's.
	 */
	public function detach_warning(): string;
}
