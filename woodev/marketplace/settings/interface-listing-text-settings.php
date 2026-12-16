<?php
/**
 * Optional settings and marketplace policy for assembled listing texts.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Settings;

use Woodev\Framework\Marketplace\Account\Account;

defined( 'ABSPATH' ) || exit;

/**
 * Implement on the adapter's Export_Facts. The rules are read locally for each account.
 *
 * @since 2.1.58
 */
interface Listing_Text_Settings {
	/**
	 * Declares the catalog field IDs and composition rules for this account.
	 *
	 * Each declared field uses assembly as its default source. A mapped source or a non-empty
	 * account or product override takes precedence. Empty overrides inherit the next value.
	 *
	 * Description blocks are `short`, `full`, `attributes` and `free_text`, in the chosen order.
	 * Omitting short and full omits the WooCommerce text block. The title check returns a merchant-facing
	 * reason for content disallowed by the marketplace, such as a price or contact details, or null.
	 * Limits count Unicode characters of the final field, including any allowed HTML.
	 *
	 * @since 2.1.58
	 * @param Account $account Account whose settings apply.
	 * @return array{
	 *     title_field?:string, description_field?:string, append_variation_values?:bool,
	 *     blocks?:list<'short'|'full'|'attributes'|'free_text'>, separator?:string,
	 *     free_text?:string, hidden_tags?:list<string>, allowed_html?:array<string,array<string,bool>>,
	 *     title_limit?:positive-int, description_limit?:positive-int, title_error?:(callable(string):?string)
	 * }
	 */
	public function listing_text_settings( Account $account ): array;
}
