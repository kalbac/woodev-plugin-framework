<?php
/**
 * The lifecycle of a marketplace that gives no task number and has its own poll cadence, scripted.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace;

use Woodev\Framework\Marketplace\Flows\Import_Poll_Schedule;

/**
 * {@see Scripted_Article_Lifecycle} polled once an hour.
 */
final class Scripted_Scheduled_Article_Lifecycle extends Scripted_Article_Lifecycle implements Import_Poll_Schedule {
	/**
	 * Returns the poll interval.
	 *
	 * @return int
	 */
	public function import_poll_interval(): int {
		return 3600;
	}
}
