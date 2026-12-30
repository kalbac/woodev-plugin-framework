<?php
/**
 * Optional initial stock and price sync flags for exported links.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Flows;

use Woodev\Framework\Marketplace\Account\Account;

defined( 'ABSPATH' ) || exit;

/**
 * Implement on the adapter's Export_Facts instance to opt into initial link sync flags.
 *
 * @since 2.1.72
 */
interface Initial_Link_Sync_Flags {
	/**
	 * Supplies independent defaults for a new exported link before it is inserted or queued.
	 *
	 * Use local data without side effects. An omitted key defaults to true. A saved link
	 * keeps its flags even if it is inserted by another request before this export writes.
	 *
	 * @since 2.1.72
	 * @param Account     $account Account the offer goes to.
	 * @param \WC_Product $product Simple product or the individual variation.
	 * @return array{sync_stock?:bool,sync_price?:bool}
	 */
	public function initial_link_sync_flags( Account $account, \WC_Product $product ): array;
}
