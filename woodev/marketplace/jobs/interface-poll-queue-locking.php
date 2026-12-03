<?php
/**
 * One writer at a time of a task's poll queue.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Taken around «is a poll waiting, cancel it, schedule one», which Action Scheduler does not do atomically.
 *
 * @since 2.1.36
 */
interface Poll_Queue_Locking {
	/**
	 * Takes the lock of a task's poll queue, waiting a short while for another request to finish.
	 *
	 * @since 2.1.36
	 *
	 * @param int $task_id Task id.
	 * @return bool False when it stayed taken.
	 */
	public function acquire( int $task_id ): bool;

	/**
	 * Releases the lock.
	 *
	 * @since 2.1.36
	 *
	 * @param int $task_id Task id.
	 * @return void
	 */
	public function release( int $task_id ): void;
}
