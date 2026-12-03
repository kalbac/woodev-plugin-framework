<?php
/**
 * The lifecycle of a marketplace with its own poll cadence, scripted.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace;

use Woodev\Framework\Marketplace\Flows\Import_Poll_Schedule;

/**
 * {@see Scripted_Card_Lifecycle} polled every {@see self::$interval} seconds.
 */
final class Scripted_Scheduled_Lifecycle extends Scripted_Card_Lifecycle implements Import_Poll_Schedule {
	/**
	 * Seconds between two polls; longer than the sweep's staleness window.
	 *
	 * @var int
	 */
	public $interval = 3600;

	/**
	 * Returns the poll interval.
	 *
	 * @return int
	 */
	public function import_poll_interval(): int {
		return $this->interval;
	}
}
