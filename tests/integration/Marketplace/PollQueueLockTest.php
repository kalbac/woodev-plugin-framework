<?php
/**
 * The lock of a task's poll queue on two real database connections.
 *
 * @package Woodev\Tests\Integration\Marketplace
 */

namespace Woodev\Tests\Integration\Marketplace;

use Woodev\Framework\Marketplace\Jobs\Poll_Queue_Lock;
use Woodev\Tests\Integration\TestCase;

/**
 * @covers \Woodev\Framework\Marketplace\Jobs\Poll_Queue_Lock
 */
class PollQueueLockTest extends TestCase {

	/**
	 * While one connection holds a task's queue another is refused after its wait; another task is free, and so is this one
	 * once released.
	 *
	 * @return void
	 */
	public function test_one_connection_at_a_time_holds_a_task_queue(): void {
		$first  = $this->lock();
		$second = $this->lock();

		$this->assertTrue( $first->acquire( 7 ) );
		$this->assertFalse( $second->acquire( 7 ) );
		$this->assertTrue( $second->acquire( 8 ) );
		$second->release( 8 );

		$first->release( 7 );

		$this->assertTrue( $second->acquire( 7 ) );
		$second->release( 7 );
	}

	/**
	 * Builds the lock on a connection of its own.
	 *
	 * @return Poll_Queue_Lock
	 */
	private function lock(): Poll_Queue_Lock {
		return new Poll_Queue_Lock( new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST ), 'woodev_poll_queue_lock_test' );
	}
}
