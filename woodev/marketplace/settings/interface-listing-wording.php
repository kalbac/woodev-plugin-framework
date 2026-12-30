<?php
/**
 * Optional listing terminology for a marketplace settings descriptor.
 *
 * @package Woodev\Framework\Marketplace\Settings
 */

namespace Woodev\Framework\Marketplace\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Names the listing shown on the shared marketplace screens.
 *
 * @since 2.1.72
 */
interface Listing_Wording {
	/**
	 * Returns the marketplace's translated listing noun.
	 *
	 * @since 2.1.72
	 * @return Listing_Noun
	 */
	public function listing_noun(): Listing_Noun;
}
