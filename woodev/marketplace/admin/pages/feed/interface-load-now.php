<?php
/**
 * Optional confirmed autoload action.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Pages\Feed;

use Woodev\Framework\Marketplace\Account\Account;

defined( 'ABSPATH' ) || exit;

/**
 * Lets a local feed page request an immediate load through its adapter.
 *
 * @since 2.1.60
 */
interface Load_Now {
	/**
	 * Reads an opaque revision for the available action from the account's saved state.
	 * Returns null when unavailable. This read must perform no remote call or write.
	 *
	 * @since 2.1.60
	 *
	 * @param Account $account Selected account.
	 * @return string|null
	 */
	public function load_now_revision( Account $account ): ?string;

	/**
	 * Requests the load after the merchant confirms. The adapter atomically checks and
	 * consumes the account-bound revision, enforces the hourly limit and records the
	 * attempt so concurrent or replayed confirmations cannot start another load.
	 * The action must leave the profile and schedule intact.
	 *
	 * @since 2.1.60
	 *
	 * @param Account $account  Authorized account.
	 * @param string  $revision Revision the merchant confirmed.
	 * @return bool Whether the adapter accepted this request.
	 */
	public function confirm_load_now( Account $account, string $revision ): bool;
}
