<?php
/**
 * The lock of a task's poll queue, without MySQL.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Support;

use Woodev\Framework\Marketplace\Jobs\Poll_Queue_Locking;

/**
 * Stands in for `GET_LOCK()`. A single thread cannot wait, so a second taker is refused where MySQL would make it wait.
 */
final class Scripted_Poll_Queue_Lock implements Poll_Queue_Locking {
	/**
	 * Locked tasks: id => true.
	 *
	 * @var array<int,bool>
	 */
	public $held = [];

	/**
	 * Takes the lock.
	 *
	 * @param int $task_id Task id.
	 * @return bool
	 */
	public function acquire( int $task_id ): bool {
		if ( isset( $this->held[ $task_id ] ) ) {
			return false;
		}

		$this->held[ $task_id ] = true;

		return true;
	}

	/**
	 * Releases the lock.
	 *
	 * @param int $task_id Task id.
	 * @return void
	 */
	public function release( int $task_id ): void {
		unset( $this->held[ $task_id ] );
	}
}
