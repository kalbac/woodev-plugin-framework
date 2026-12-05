<?php
/**
 * Optional ledger part: putting a claimed event back without an attempt.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Ledger;

defined( 'ABSPATH' ) || exit;

/**
 * An {@see Event_Ledger} that can also give a claimed event back unworked. Optional, detected with `instanceof`: over a ledger without
 * it a postponed event takes the ordinary failure path.
 *
 * @since 2.1.39
 */
interface Defers_Events {
	/**
	 * Releases a claimed event as due after the delay and gives back the attempt the claim counted.
	 *
	 * @since 2.1.39
	 *
	 * @param int    $event_id Row id.
	 * @param string $token    Claim token.
	 * @param int    $delay    Seconds until the event is due again.
	 * @param string $note     Why the event waits.
	 * @return bool False when the token no longer owns the row.
	 */
	public function defer( int $event_id, string $token, int $delay, string $note ): bool;
}
