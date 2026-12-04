<?php
/**
 * The delay and the failure count a task's poll must keep.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Jobs;

use Woodev\Framework\Marketplace\Ledger\Async_Task;
use Woodev\Framework\Marketplace\Ledger\Task_Ledger;

defined( 'ABSPATH' ) || exit;

/**
 * Stores on the task row how many polls failed in a row and until when the marketplace is left alone. A poll that can be brought
 * forward ({@see \Woodev\Framework\Marketplace\Flows\Import_Poll_Schedule}) reads it, so no early run restarts the failure ladder
 * or cuts a backoff, a throttle wait or an account pause short. A poll that succeeds clears it.
 *
 * @since 2.1.36
 */
final class Poll_Hold {
	private const FAILURES = 'failures';
	private const UNTIL    = 'until';

	/**
	 * Task ledger.
	 *
	 * @var Task_Ledger
	 */
	private $ledger;

	/**
	 * Clock: `function (): int`.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * The name the hold has in the task's result.
	 *
	 * @var string
	 */
	private $key;

	/**
	 * Creates the holds of a ledger's tasks.
	 *
	 * @since 2.1.36
	 *
	 * @param Task_Ledger $ledger Task ledger.
	 * @param callable    $clock  `function (): int`.
	 * @param string      $key    The `Async_Task::RESULT_*` name the hold is stored under.
	 */
	public function __construct( Task_Ledger $ledger, callable $clock, string $key = Async_Task::RESULT_POLL_HOLD ) {
		$this->ledger = $ledger;
		$this->clock  = $clock;
		$this->key    = $key;
	}

	/**
	 * Returns how many polls of the task failed in a row.
	 *
	 * @since 2.1.36
	 *
	 * @param Async_Task $task Task.
	 * @return int
	 */
	public function failures( Async_Task $task ): int {
		return (int) ( $this->entry( $task )[ self::FAILURES ] ?? 0 );
	}

	/**
	 * Returns how long the marketplace is still to be left alone.
	 *
	 * @since 2.1.36
	 *
	 * @param Async_Task $task Task.
	 * @return int Seconds; 0 when a poll may run now.
	 */
	public function seconds_left( Async_Task $task ): int {
		return max( 0, (int) ( $this->entry( $task )[ self::UNTIL ] ?? 0 ) - (int) call_user_func( $this->clock ) );
	}

	/**
	 * Stores the hold of a poll that is tried again.
	 *
	 * @since 2.1.36
	 *
	 * @param int $task_id  Task id.
	 * @param int $failures Failed polls in a row.
	 * @param int $delay    Seconds the marketplace is left alone.
	 * @return void
	 * @throws \RuntimeException When the database refuses the write.
	 */
	public function keep( int $task_id, int $failures, int $delay ): void {
		$this->ledger->merge_result(
			$task_id,
			[
				$this->key => [
					self::FAILURES => $failures,
					self::UNTIL    => (int) call_user_func( $this->clock ) + $delay,
				],
			]
		);
	}

	/**
	 * Forgets the hold of a task that has one.
	 *
	 * @since 2.1.36
	 *
	 * @param Async_Task $task Task as read before the poll.
	 * @return void
	 * @throws \RuntimeException When the database refuses the write.
	 */
	public function clear( Async_Task $task ): void {
		if ( [] !== $this->entry( $task ) ) {
			$this->ledger->merge_result( (int) $task->task_id(), [ $this->key => null ] );
		}
	}

	/**
	 * Returns the stored hold.
	 *
	 * @param Async_Task $task Task.
	 * @return array<string,int>
	 */
	private function entry( Async_Task $task ): array {
		return (array) ( $task->result()[ $this->key ] ?? [] );
	}
}
