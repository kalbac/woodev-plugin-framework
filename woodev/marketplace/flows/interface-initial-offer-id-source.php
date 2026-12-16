<?php
/**
 * Optional account-specific source of an offer's first article.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Flows;

use Woodev\Framework\Marketplace\Account\Account;

defined( 'ABSPATH' ) || exit;

/**
 * Implement on the adapter that supplies Export_Facts. The framework chooses the article before it queues the first export.
 *
 * @since 2.1.59
 */
interface Initial_Offer_Id_Source {
	/**
	 * Computes the configured article, including any prefix, for the sellable unit. Use local data only.
	 *
	 * The result must already satisfy the adapter's article policy. Return null if the configured source has no usable value.
	 * The framework refuses the export in that case. An existing frozen article or a valid explicitly pinned article wins.
	 *
	 * @since 2.1.59
	 *
	 * @param Account     $account Account the offer goes to.
	 * @param \WC_Product $product Simple product or the individual variation.
	 * @return string|null
	 */
	public function initial_offer_id( Account $account, \WC_Product $product ): ?string;
}
