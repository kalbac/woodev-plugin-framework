<?php
/**
 * Scheduling of the export jobs.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Action Scheduler calls for `woodev_{plugin id}_export_batch` (args `[ account_id, link_ids, attempt ]`, at most
 * {@see self::BATCH_SIZE} links unless one group is larger) and `woodev_{plugin id}_poll_task` (args `[ task_id, attempt ]`), plus
 * the recurring recovery sweep `poll_task( 0, 0 )`. Action Scheduler's own retry is not used: the runners reschedule themselves with
 * an attempt counter.
 *
 * @since 2.1.0
 */
final class Export_Scheduler {
	public const EXPORT_JOB = 'export_batch';
	public const POLL_JOB   = 'poll_task';

	/**
	 * Name of the action that wakes the open import tasks of an account.
	 */
	public const RESULTS_ARRIVED = 'import_results_arrived';

	/**
	 * Most links in one `export_batch` (one import request); only a single group larger than this goes over it.
	 */
	public const BATCH_SIZE = 100;

	/**
	 * Seconds between two recovery sweeps (`poll_task( 0 )`).
	 */
	public const SWEEP_INTERVAL = 900;

	/**
	 * Job names of the plugin.
	 *
	 * @var Job_Names
	 */
	private $names;

	/**
	 * Lock of a task's poll queue, or null when nothing replaces polls.
	 *
	 * @var Poll_Queue_Locking|null
	 */
	private $lock;

	/**
	 * Creates the scheduler.
	 *
	 * @since 2.1.0
	 * @since 2.1.36 `$lock`.
	 *
	 * @param Job_Names               $names Job names of the plugin.
	 * @param Poll_Queue_Locking|null $lock  Lock taken around {@see self::replace_poll()},
	 *                                       {@see self::replace_ordinary_poll()} and {@see self::poll_unless_pending()}.
	 */
	public function __construct( Job_Names $names, ?Poll_Queue_Locking $lock = null ) {
		$this->names = $names;
		$this->lock  = $lock;
	}

	/**
	 * Returns the hook of the export batch.
	 *
	 * @since 2.1.0
	 *
	 * @return string
	 */
	public function export_hook(): string {
		return $this->names->hook( self::EXPORT_JOB );
	}

	/**
	 * Returns the hook of the task poll.
	 *
	 * @since 2.1.0
	 *
	 * @return string
	 */
	public function poll_hook(): string {
		return $this->names->hook( self::POLL_JOB );
	}

	/**
	 * Makes sure the recurring recovery sweep exists.
	 *
	 * @since 2.1.0
	 *
	 * @param bool $local_feed Whether to schedule local export recovery.
	 * @return void
	 * @throws \RuntimeException When Action Scheduler did not create it.
	 */
	public function ensure_sweep( bool $local_feed = false ): void {
		$hook = $local_feed ? $this->feed_sweep_hook() : $this->poll_hook();
		$args = $local_feed ? [] : [ 0, 0 ];

		if ( as_has_scheduled_action( $hook, $args, $this->names->group() ) ) {
			return;
		}

		if ( ! as_schedule_recurring_action( time() + self::SWEEP_INTERVAL, self::SWEEP_INTERVAL, $hook, $args, $this->names->group() ) ) {
			throw new \RuntimeException( 'Action Scheduler did not create the export recovery sweep.' );
		}
	}

	/**
	 * Local feed recovery action.
	 *
	 * @internal
	 * @since 2.1.66
	 *
	 * @return string
	 */
	public function feed_sweep_hook(): string {
		return $this->names->hook( 'feed_export_sweep' );
	}

	/**
	 * Queues the export of links, in batches of {@see self::BATCH_SIZE}. Links of one group go into one batch, which is larger than
	 * that only when the group alone is. Every batch is tried even when an earlier one was refused, so one bad moment of Action
	 * Scheduler strands as few links as possible.
	 *
	 * @since 2.1.0
	 *
	 * @since 2.1.21 `$groups`.
	 *
	 * @param int               $account_id Account id.
	 * @param int[]             $link_ids   Link ids.
	 * @param array<int,string> $groups     Link id => the group it is sent with; a link that is absent, or has '', stands alone.
	 * @return int Batches queued.
	 * @throws Export_Not_Scheduled When Action Scheduler refused or threw on a batch; it names the links of those batches.
	 */
	public function queue_export( int $account_id, array $link_ids, array $groups = [] ): int {
		$batches     = $this->batches( array_values( array_unique( array_map( 'intval', $link_ids ) ) ), $groups );
		$unscheduled = [];

		foreach ( $batches as $batch ) {
			if ( ! $this->enqueue_batch( $account_id, $batch ) ) {
				$unscheduled = array_merge( $unscheduled, $batch );
			}
		}

		if ( [] !== $unscheduled ) {
			throw new Export_Not_Scheduled( $unscheduled );
		}

		return count( $batches );
	}

	/**
	 * Packs links into batches in their order, never cutting a group. A group takes the place of its first link.
	 *
	 * @param int[]             $link_ids Link ids.
	 * @param array<int,string> $groups   Link id => group.
	 * @return array<int,int[]>
	 */
	private function batches( array $link_ids, array $groups ): array {
		$units = [];

		foreach ( $link_ids as $link_id ) {
			$group = (string) ( $groups[ $link_id ] ?? '' );

			$units[ '' === $group ? 'link ' . $link_id : 'group ' . $group ][] = $link_id;
		}

		$batches = [];
		$batch   = [];

		foreach ( $units as $unit ) {
			if ( [] !== $batch && count( $batch ) + count( $unit ) > self::BATCH_SIZE ) {
				$batches[] = $batch;
				$batch     = [];
			}

			$batch = array_merge( $batch, $unit );
		}

		if ( [] !== $batch ) {
			$batches[] = $batch;
		}

		return $batches;
	}

	/**
	 * Queues one batch.
	 *
	 * @param int   $account_id Account id.
	 * @param int[] $batch      Link ids.
	 * @return bool False when Action Scheduler refused it or threw.
	 */
	private function enqueue_batch( int $account_id, array $batch ): bool {
		try {
			return 0 !== as_enqueue_async_action( $this->export_hook(), [ $account_id, $batch, 0 ], $this->names->group() );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Schedules an export batch again.
	 *
	 * @since 2.1.0
	 *
	 * @param int   $account_id Account id.
	 * @param int[] $link_ids   Link ids.
	 * @param int   $attempt    Failed attempts so far.
	 * @param int   $delay      Seconds to wait.
	 * @param int   $task_id    Recoverable local task, or 0.
	 * @return void
	 * @throws \RuntimeException When Action Scheduler refuses the action.
	 */
	public function retry_export( int $account_id, array $link_ids, int $attempt, int $delay, int $task_id = 0 ): void {
		$args = [ $account_id, array_values( array_map( 'intval', $link_ids ) ), $attempt ];
		if ( $task_id > 0 ) {
			$args[] = $task_id;
		}

		$this->single( $this->export_hook(), $args, $delay );
	}

	/**
	 * Whether Action Scheduler already owns this exact local retry, including delayed actions.
	 *
	 * @internal
	 * @since 2.1.66
	 *
	 * @param int   $account_id Account.
	 * @param int[] $link_ids   Retry batch.
	 * @param int   $attempt    Attempt number.
	 * @param int   $task_id    Recoverable local task.
	 * @return bool
	 */
	public function has_local_retry( int $account_id, array $link_ids, int $attempt, int $task_id ): bool {
		return as_has_scheduled_action( $this->export_hook(), [ $account_id, $link_ids, $attempt, $task_id ], $this->names->group() );
	}

	/**
	 * Schedules the next poll of a task.
	 *
	 * @since 2.1.0
	 *
	 * @param int $task_id Task id.
	 * @param int $attempt Failed polls in a row.
	 * @param int $delay   Seconds to wait.
	 * @return void
	 * @throws \RuntimeException When Action Scheduler refuses the action.
	 */
	public function poll_later( int $task_id, int $attempt, int $delay ): void {
		$this->single( $this->poll_hook(), [ $task_id, $attempt ], $delay );
	}

	/**
	 * Returns the hook an adapter's plugin fires, with the account id, when the import results of that account have arrived
	 * ({@see \Woodev\Framework\Marketplace\Flows\Import_Poll_Schedule}).
	 *
	 * @since 2.1.36
	 *
	 * @return string
	 */
	public function results_arrived_hook(): string {
		return $this->names->hook( self::RESULTS_ARRIVED );
	}

	/**
	 * Schedules a poll in place of any that waits, so the task never runs on two chains of polls.
	 *
	 * @since 2.1.36
	 *
	 * @param int $task_id Task id.
	 * @param int $attempt Failed polls in a row.
	 * @param int $delay   Seconds to wait.
	 * @return void
	 * @throws \RuntimeException When the queue stayed locked or Action Scheduler refuses the action.
	 */
	public function replace_poll( int $task_id, int $attempt, int $delay ): void {
		$this->locked(
			$task_id,
			function () use ( $task_id, $attempt, $delay ): void {
				$this->cancel_pending_polls( $task_id );
				$this->poll_later( $task_id, $attempt, $delay );
			}
		);
	}

	/**
	 * Schedules a poll in place of a waiting ordinary one. A waiting retry (an attempt above zero) stands, and nothing is added.
	 *
	 * @since 2.1.36
	 *
	 * @param int $task_id Task id.
	 * @param int $attempt Failed polls in a row.
	 * @param int $delay   Seconds to wait.
	 * @return void
	 * @throws \RuntimeException When the queue stayed locked or Action Scheduler refuses the action.
	 */
	public function replace_ordinary_poll( int $task_id, int $attempt, int $delay ): void {
		$this->locked(
			$task_id,
			function () use ( $task_id, $attempt, $delay ): void {
				if ( ! $this->has_pending_poll( $task_id, 1 ) ) {
					$this->cancel_pending_polls( $task_id );
					$this->poll_later( $task_id, $attempt, $delay );
				}
			}
		);
	}

	/**
	 * Schedules a poll only when none waits; a running one does not count.
	 *
	 * @since 2.1.36
	 *
	 * @param int $task_id Task id.
	 * @param int $delay   Seconds to wait.
	 * @return void
	 * @throws \RuntimeException When the queue stayed locked or Action Scheduler refuses the action.
	 */
	public function poll_unless_pending( int $task_id, int $delay ): void {
		$this->locked(
			$task_id,
			function () use ( $task_id, $delay ): void {
				if ( ! $this->has_pending_poll( $task_id ) ) {
					$this->poll_later( $task_id, 0, $delay );
				}
			}
		);
	}

	/**
	 * Runs a change of the task's poll queue while no other request changes it.
	 *
	 * @param int      $task_id Task id.
	 * @param callable $change  `function (): void`.
	 * @return void
	 * @throws \RuntimeException When the queue stayed locked.
	 */
	private function locked( int $task_id, callable $change ): void {
		if ( null === $this->lock ) {
			$change();

			return;
		}

		if ( ! $this->lock->acquire( $task_id ) ) {
			throw new \RuntimeException( 'The poll queue of task ' . $task_id . ' is locked by another request.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		try {
			$change();
		} finally {
			$this->lock->release( $task_id );
		}
	}

	/**
	 * Tells whether a poll of the task waits in the queue.
	 *
	 * @param int $task_id       Task id.
	 * @param int $least_attempt Counts only polls scheduled with this attempt or a later one.
	 * @return bool
	 */
	private function has_pending_poll( int $task_id, int $least_attempt = 0 ): bool {
		foreach ( array_slice( $this->poll_arguments( $task_id ), $least_attempt ) as $args ) {
			$pending = as_get_scheduled_actions(
				[
					'hook'     => $this->poll_hook(),
					'args'     => $args,
					'group'    => $this->names->group(),
					'status'   => 'pending',
					'per_page' => 1,
				],
				'ids'
			);

			if ( is_array( $pending ) && [] !== $pending ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Removes the polls of the task that wait in the queue.
	 *
	 * @param int $task_id Task id.
	 * @return void
	 */
	private function cancel_pending_polls( int $task_id ): void {
		foreach ( $this->poll_arguments( $task_id ) as $args ) {
			as_unschedule_all_actions( $this->poll_hook(), $args, $this->names->group() );
		}
	}

	/**
	 * Lists the argument lists a poll of the task can be queued with: one per attempt of the failure ladder.
	 *
	 * @param int $task_id Task id.
	 * @return array<int,int[]>
	 */
	private function poll_arguments( int $task_id ): array {
		return array_map(
			static function ( int $attempt ) use ( $task_id ): array {
				return [ $task_id, $attempt ];
			},
			range( 0, Poll_Task_Runner::MAX_ATTEMPTS - 1 )
		);
	}

	/**
	 * Schedules a single action.
	 *
	 * @param string       $hook  Hook.
	 * @param array<mixed> $args  Arguments.
	 * @param int          $delay Seconds to wait.
	 * @return void
	 * @throws \RuntimeException When Action Scheduler answers 0.
	 */
	private function single( string $hook, array $args, int $delay ): void {
		if ( 0 === as_schedule_single_action( time() + max( 0, $delay ), $hook, $args, $this->names->group() ) ) {
			throw new \RuntimeException( 'Action Scheduler did not schedule ' . $hook . '.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}
	}
}
