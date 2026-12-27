<?php
/**
 * A cancellation that takes no reason.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Order;

defined( 'ABSPATH' ) || exit;

/**
 * An optional form of {@see Order_Canceller} for a marketplace whose cancellation takes no reason. The framework then offers no
 * reason list: it never calls {@see Order_Canceller::reasons()} or {@see Order_Canceller::other_reason_id()} (both may answer an
 * empty list and 0), and calls {@see Order_Canceller::cancel()} with the reason id 0 and an empty message. The `title` that call
 * returns may be empty: the order note then names no reason.
 *
 * Since 2.1.71, a `Cancel_Refused` with a 4xx status other than 408 must mean the cancellation definitely did not happen.
 * Use status 502 or let the failure propagate when the request may have been applied. On acceptance or uncertainty the framework
 * blocks another send for the same posting and invokes the existing `queue_refresh()` to let the normal order observation settle it.
 * The default exception status is 409, a confirmed refusal here. A still-open snapshot is not a refusal. Adapters using 502
 * for confirmed refusals must distinguish them before adopting this path.
 *
 * An empty list from `reasons()` of a canceller that is not one of these still means «the marketplace gave no reasons, try later».
 *
 * @since 2.1.27
 */
interface Reasonless_Canceller extends Order_Canceller {
	/**
	 * Says what the merchant should know before confirming, for example that a seller's cancellation is penalised.
	 *
	 * @since 2.1.27
	 *
	 * @return string The sentence for the merchant, in Russian; empty for none.
	 */
	public function cancel_warning(): string;
}
