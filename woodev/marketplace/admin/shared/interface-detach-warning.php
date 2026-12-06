<?php
/**
 * What the marketplace's cards go on doing after their link is taken off or their state is reset.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Shared;

defined( 'ABSPATH' ) || exit;

/**
 * An optional capability of the adapter. Every confirmation that takes a card's link off, and every confirmation of «Сбросить
 * состояние» of a card that was created on the marketplace, warns that the stock stays there and the card keeps selling
 * ({@see Detach_Warning_Text}). With this interface the adapter says it in its own words, for a marketplace where the sentence of
 * the framework is not exact; the words must suit both actions.
 *
 * @since 2.1.44
 * @since 2.1.46 Shown by the confirmations of a reset too.
 */
interface Detach_Warning {
	/**
	 * Words the warning of taking a link off or resetting a card's state.
	 *
	 * @since 2.1.44
	 *
	 * @return string Whole sentences, shown to the merchant; an empty string keeps the framework's.
	 */
	public function detach_warning(): string;
}
