<?php
/**
 * The diagnostics' overdue count on the real Action Scheduler.
 *
 * The unit test's stand-in store takes whatever date it is given; the real `ActionScheduler_DBStore::query_actions()` applies the
 * `date` filter only to a `\DateTime`, so a date string counted every pending action of the plugin (#2274).
 *
 * @package Woodev\Tests\Integration
 */

namespace Woodev\Tests\Integration\Marketplace;

use Woodev\Framework\Marketplace\Admin\Diagnostics\Queue_Health;
use Woodev\Framework\Marketplace\Jobs\Job_Names;
use Woodev\Tests\Integration\TestCase;

class QueueHealthOverdueActionSchedulerTest extends TestCase {
	private const PLUGIN_ID = 'woodev-itest-overdue';

	/**
	 * One action is well past its time, one is an hour ahead, one is late by less than the grace window: the count is the first.
	 *
	 * @return void
	 */
	public function test_only_the_pending_actions_past_their_time_are_overdue_on_the_real_store(): void {
		$names = new Job_Names( self::PLUGIN_ID );

		$this->schedule( $names, 'overdue', time() - HOUR_IN_SECONDS );
		$this->schedule( $names, 'future', time() + HOUR_IN_SECONDS );
		$this->schedule( $names, 'just_due', time() - Queue_Health::OVERDUE_GRACE_SECONDS / 2 );

		global $wpdb;

		$queue = new Queue_Health( $wpdb, $names );

		$this->assertSame( 1, $queue->overdue_count() );
	}

	/**
	 * Schedules a pending job in the plugin's group.
	 *
	 * @param Job_Names $names     Job names of the plugin.
	 * @param string    $hook_name Hook name suffix.
	 * @param int       $when      Unix time the job is due.
	 * @return void
	 */
	private function schedule( Job_Names $names, string $hook_name, int $when ): void {
		$id = as_schedule_single_action( $when, 'woodev_itest_overdue_' . $hook_name, [], $names->group() );

		$this->assertGreaterThan( 0, $id, 'Action Scheduler accepted ' . $hook_name );
	}
}
