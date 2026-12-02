<?php
/**
 * The marketplace's own badge tones for its posting statuses.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Shared;

defined( 'ABSPATH' ) || exit;

/**
 * An optional refinement of {@see Posting_Status_Names}: an adapter whose status codes are not the ones {@see Posting_Status_Text}
 * knows (Wildberries' `new/waiting`, `complete/sold`) says what tone each badge has, so the screens do not show them all grey.
 * The framework asks it first and falls back to its own map for a code the adapter leaves unsaid.
 *
 * @since 2.1.34
 */
interface Posting_Status_Tones extends Posting_Status_Names {
	/**
	 * Gives the badge tone of a posting status.
	 *
	 * @since 2.1.34
	 *
	 * @param string $status The marketplace's status, as stored.
	 * @return string `success`, `danger`, `warning`, `info` or `neutral`; an empty string for a status the adapter says nothing about.
	 */
	public function posting_status_tone( string $status ): string;
}
