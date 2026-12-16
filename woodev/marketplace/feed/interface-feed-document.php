<?php
/**
 * Optional catalogue file document contract.
 *
 * @package Woodev\Framework\Marketplace\Feed
 */

namespace Woodev\Framework\Marketplace\Feed;

use Woodev\Framework\Marketplace\Account\Account;

defined( 'ABSPATH' ) || exit;

/**
 * An adapter implements this contract alongside Marketplace_Adapter, uses
 * Feed_Export_Gateway and reads import results through Article_Keyed_Lifecycle.
 *
 * @since 2.1.56
 */
interface Feed_Document {
	/**
	 * Starts the document.
	 *
	 * @since 2.1.56
	 *
	 * @param Account $account Account whose catalogue is being built.
	 * @return string
	 */
	public function feed_head( Account $account ): string;

	/**
	 * Ends the document.
	 *
	 * @since 2.1.56
	 *
	 * @param Account $account Account whose catalogue is being built.
	 * @return string
	 */
	public function feed_tail( Account $account ): string;

	/**
	 * Renders one stored item. Rendering uses the stored snapshot and price.
	 *
	 * @since 2.1.56
	 *
	 * @param array<string,mixed> $item  Stored item.
	 * @param string              $price Stored decimal price.
	 * @return string
	 */
	public function feed_item( array $item, string $price ): string;

	/**
	 * Renders one closed item in the document's format, with the same article and a validity end in the past.
	 *
	 * @since 2.1.56
	 *
	 * @param array<string,mixed> $item  Stored item.
	 * @param string              $price Stored decimal price.
	 * @return string
	 */
	public function feed_closed_item( array $item, string $price ): string;

	/**
	 * Returns the media type, such as application/xml.
	 *
	 * @since 2.1.56
	 *
	 * @return string
	 */
	public function feed_content_type(): string;

	/**
	 * Returns the maximum document size in bytes and the maximum item count.
	 *
	 * @since 2.1.56
	 *
	 * @return array{bytes:positive-int,items:positive-int}
	 */
	public function feed_limits(): array;
}
