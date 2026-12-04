<?php
/**
 * How often a finished task may be asked for a late result.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Jobs;

use Woodev\Framework\Marketplace\Ledger\Async_Task;
use Woodev\Framework\Marketplace\Ledger\Task_Ledger;

defined( 'ABSPATH' ) || exit;

/**
 * The limits of the late reads of one task, stored on its row ({@see Async_Task::RESULT_LATE_READS}):
 *
 * - after a read that succeeded the task is left alone for {@see self::QUIET} seconds, whatever signals arrive;
 * - failed reads in a row wait on the {@see Backoff} ladder, and the {@see Poll_Task_Runner::MAX_ATTEMPTS}th stops the late reads of
 *   the task for good. Its links keep the error the deadline left.
 *
 * An attempt is stored before the request leaves, so a run that dies in it counts, and a row that cannot be written asks nothing.
 * A throttle and an account pause are waits, not failures.
 *
 * @since 2.1.37
 */
final class Late_Reads {
	public const QUIET = 3600;

	/**
	 * Failures and waits, under their own name in the task's result.
	 *
	 * @var Poll_Hold
	 */
	private $hold;

	/**
	 * Creates the limits of a ledger's tasks.
	 *
	 * @since 2.1.37
	 *
	 * @param Task_Ledger $ledger Task ledger.
	 * @param callable    $clock  `function (): int`.
	 */
	public function __construct( Task_Ledger $ledger, callable $clock ) {
		$this->hold = new Poll_Hold( $ledger, $clock, Async_Task::RESULT_LATE_READS );
	}

	/**
	 * Tells whether the late reads of a task failed too often to go on.
	 *
	 * @since 2.1.37
	 *
	 * @param Async_Task $task Task.
	 * @return bool
	 */
	public function are_stopped( Async_Task $task ): bool {
		return $this->hold->failures( $task ) >= Poll_Task_Runner::MAX_ATTEMPTS;
	}

	/**
	 * Returns how long the task is still to be left alone.
	 *
	 * @since 2.1.37
	 *
	 * @param Async_Task $task Task.
	 * @return int Seconds; 0 when it may be read now.
	 */
	public function seconds_left( Async_Task $task ): int {
		return $this->hold->seconds_left( $task );
	}

	/**
	 * Counts a read that is about to leave, as failed until {@see self::succeeded()} or {@see self::wait()} says otherwise.
	 *
	 * @since 2.1.37
	 *
	 * @param Async_Task $task Task.
	 * @return int The number of this attempt among the failed reads in a row.
	 * @throws \RuntimeException When the database refuses the write.
	 */
	public function begin( Async_Task $task ): int {
		$attempt = $this->hold->failures( $task ) + 1;

		$this->hold->keep( (int) $task->task_id(), $attempt, Backoff::seconds_after( $attempt ) );

		return $attempt;
	}

	/**
	 * Forgets the failures and starts the quiet time.
	 *
	 * @since 2.1.37
	 *
	 * @param int $task_id Task id.
	 * @return void
	 * @throws \RuntimeException When the database refuses the write.
	 */
	public function succeeded( int $task_id ): void {
		$this->hold->keep( $task_id, 0, self::QUIET );
	}

	/**
	 * Takes an attempt back from the failures: the marketplace only asked to wait.
	 *
	 * @since 2.1.37
	 *
	 * @param int $task_id Task id.
	 * @param int $attempt What {@see self::begin()} returned.
	 * @param int $delay   Seconds to wait.
	 * @return void
	 * @throws \RuntimeException When the database refuses the write.
	 */
	public function wait( int $task_id, int $attempt, int $delay ): void {
		$this->hold->keep( $task_id, $attempt - 1, $delay );
	}
}
