<?php
/**
 * Optional independent catalogue file publication.
 *
 * @package Woodev\Framework\Marketplace\Feed
 */

namespace Woodev\Framework\Marketplace\Feed;

defined( 'ABSPATH' ) || exit();

/**
 * Opts an adapter into staging and serving its catalogue file locally.
 *
 * The adapter supplies a Feed_Export_Gateway. Publication uses the usual shop
 * mappings and validation. Its tasks complete at snapshot storage and do not
 * drive a marketplace import, directory lookup, stock or price synchronisation.
 *
 * @since 2.1.66
 */
interface Local_Feed_Publication extends Feed_Document {
	/**
	 * Name of the existing listing ID in the local link store, if one is used.
	 *
	 * @since 2.1.66
	 *
	 * @return string Empty when the adapter has no listing ID to read locally.
	 */
	public function feed_listing_id_name(): string;
}
