<?php
/**
 * Optional local autoload page contract.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Pages\Feed;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Feed\Feed_Document;

defined( 'ABSPATH' ) || exit;

/**
 * Opts a feed adapter into the autoload page. The plugin's write gate must be a local check
 * without writes or scheduling work, since the page reads it to expose available actions.
 *
 * @since 2.1.62
 */
interface Local_Feed_Page extends Feed_Document {
	/**
	 * Reads the selected account's saved autoload data. Values are merchant-facing plain text.
	 * Omit unavailable fields. Never include credentials, fetch remote data, or queue a refresh here.
	 *
	 * @since 2.1.62
	 *
	 * @param Account $account Selected account.
	 * @return array{profile?:string,schedule?:list<string>,last_load?:string,reconciliation?:list<array{article:string,status:string}>}
	 */
	public function local_feed_snapshot( Account $account ): array;
}
