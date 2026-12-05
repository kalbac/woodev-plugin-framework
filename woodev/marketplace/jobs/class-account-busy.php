<?php
/**
 * An event handler's «my account is busy, give me the event later».
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by an {@see Event_Handler} that needs the account claim ({@see Job_Gate::claim()}) and finds it held by another run. A busy
 * account is not a failure of the event, so {@see Drain_Events_Runner} puts the event back for {@see Job_Gate::BUSY_DELAY} without
 * spending one of its attempts. An event older than {@see Drain_Events_Runner::BUSY_MAX_AGE} is not put back any more: the exception
 * then counts as an ordinary failure (an attempt, the back-off, `failed` after the last one).
 *
 * The same event is handled again later, so throw it before the work, or only after work that is safe to repeat.
 *
 * @since 2.1.39
 */
final class Account_Busy extends \RuntimeException {
}
