<?php
/**
 * Opt-in for recording complete XML responses.
 *
 * @package Woodev\Framework\Marketplace\Feed
 */

namespace Woodev\Framework\Marketplace\Feed;

defined( 'ABSPATH' ) || exit;

/**
 * Marks an XML document whose offer versions can be reconciled against a download.
 *
 * The fragment for an offer must be determined by its stored item, price and
 * withdrawal state.
 *
 * @since 2.1.60
 */
interface Tracks_Feed_Exposure extends Feed_Document {
}
