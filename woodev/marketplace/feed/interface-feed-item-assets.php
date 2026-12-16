<?php
/**
 * Optional dependencies of a stored feed item.
 *
 * @package Woodev\Framework\Marketplace\Feed
 */

namespace Woodev\Framework\Marketplace\Feed;

defined( 'ABSPATH' ) || exit;

/**
 * Implement alongside Feed_Document to track item media.
 *
 * @since 2.1.59
 */
interface Feed_Item_Assets {
	/**
	 * Declares the sources that can change this item and the staged files its renderers can use.
	 *
	 * @since 2.1.59
	 *
	 * @param array<string,mixed> $item Canonical snapshot passed to the item renderers.
	 * @return array{attachment_ids:int[],asset_ids:string[]}
	 */
	public function feed_item_assets( array $item ): array;
}
