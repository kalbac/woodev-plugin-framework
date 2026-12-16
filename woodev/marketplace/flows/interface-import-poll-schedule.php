<?php
/**
 * How often a marketplace's import result is asked.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Flows;

defined( 'ABSPATH' ) || exit;

/**
 * Optional: a {@see Card_Lifecycle} implements it when its results arrive on the marketplace's own clock, so that asking every
 * minute, and later every five, only burns idle runs. The interval replaces both periods of the `poll_task` job
 * ({@see \Woodev\Framework\Marketplace\Jobs\Poll_Task_Runner::FAST_INTERVAL} and
 * {@see \Woodev\Framework\Marketplace\Jobs\Poll_Task_Runner::SLOW_INTERVAL}); the first poll follows the submit by the same time.
 *
 * When results arrive earlier, the adapter's plugin says so with
 * `do_action( 'woodev_{plugin id}_import_results_arrived', $account_id )` and the account's open tasks are polled at once.
 * A task has at most one pending poll. A task waiting after a failure, a throttle or an account pause is not woken: the wait and
 * the failure count stand ({@see \Woodev\Framework\Marketplace\Jobs\Poll_Hold}).
 * File adapters can also report a terminal success through
 * {@see \Woodev\Framework\Marketplace\Feed\Feed_Export_Gateway::observe_import_report()}.
 *
 * Deadlines ({@see Import_Deadlines}) are checked when a task is polled, so one may pass up to one interval late. A result that
 * arrives after a deadline is not lost: «results arrived» also wakes the finished tasks whose links a deadline failed, and their
 * poll asks the lifecycle about those links only. A final answer moves the link; no answer leaves it failed. One signal wakes at
 * most {@see \Woodev\Framework\Marketplace\Jobs\Poll_Task_Runner::LATE_WAKE_LIMIT} such tasks in turn, a task is read at most once
 * in {@see \Woodev\Framework\Marketplace\Jobs\Late_Reads::QUIET} seconds, and five failed reads in a row end its late reads.
 *
 * @since 2.1.36
 */
interface Import_Poll_Schedule {
	/**
	 * Returns the time between two polls of an open import task.
	 *
	 * @since 2.1.36
	 *
	 * @return int Seconds, above zero.
	 */
	public function import_poll_interval(): int;
}
