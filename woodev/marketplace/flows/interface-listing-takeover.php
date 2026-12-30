<?php
namespace Woodev\Framework\Marketplace\Flows;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Feed\Local_Feed_Publication;

defined( 'ABSPATH' ) || exit;

/**
 * Opts a local feed adapter into the existing-listing notice before export.
 *
 * Publication access and first admission still use the standard export gates.
 *
 * @since 2.1.73
 */
interface Listing_Takeover extends Local_Feed_Publication {
	/**
	 * Supplies wording from local data only, or lets the framework use its standard notice.
	 *
	 * @since 2.1.73
	 * @param Account $account Selected publication account.
	 * @return string|null Notice shown before export, or null for the standard wording.
	 */
	public function listing_takeover_warning( Account $account ): ?string;
}
