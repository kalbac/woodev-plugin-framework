<?php
/**
 * Catalogue file assembly scheduling.
 *
 * @package Woodev\Framework\Marketplace\Jobs
 */

namespace Woodev\Framework\Marketplace\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Coalesces build requests per account and ensures a daily recovery run.
 *
 * @since 2.1.56
 */
final class Feed_Jobs {

	private const DAY = 86400;

	private Job_Names $names;

	/**
	 * Uses the marketplace's Action Scheduler group.
	 *
	 * @since 2.1.56
	 *
	 * @param Job_Names $names Job names.
	 */
	public function __construct( Job_Names $names ) {
		$this->names = $names;
	}

	/**
	 * Registers the assembly and daily recovery callbacks.
	 *
	 * @since 2.1.56
	 *
	 * @param callable $run   Build one account.
	 * @param callable $daily Request a build for each account.
	 * @return void
	 */
	public function register( callable $run, callable $daily ): void {
		$hook  = $this->names->hook( 'feed_daily' );
		$group = $this->names->group();

		add_action( $this->names->hook( 'feed_build' ), $run );
		add_action( $hook, $daily );
		add_action(
			'action_scheduler_init',
			static function () use ( $hook, $group ): void {
				if ( ! as_has_scheduled_action( $hook, [], $group ) ) {
					as_schedule_recurring_action( time() + self::DAY, self::DAY, $hook, [], $group, true );
				}
			}
		);
	}

	/**
	 * Schedules a single account action. A running action can queue its successor.
	 *
	 * @since 2.1.56
	 *
	 * @param int  $account_id Account id.
	 * @param int  $at         Earliest run time.
	 * @param bool $watchdog   Whether this action recovers a terminated step.
	 * @return void
	 */
	public function queue( int $account_id, int $at, bool $watchdog = false ): void {
		$this->queue_at( 'feed_build', $account_id, $at, $watchdog );
	}

	/**
	 * Schedules a snapshot refresh independently of document assembly.
	 *
	 * @since 2.1.57
	 * @param int  $account_id Account id.
	 * @param int  $at         Earliest run time.
	 * @param bool $watchdog   Whether this action recovers a terminated refresh.
	 * @return void
	 */
	public function queue_refresh( int $account_id, int $at, bool $watchdog = false ): void {
		$this->queue_at( 'feed_refresh', $account_id, $at, $watchdog );
	}

	/**
	 * Schedules the earliest outstanding action for an account and operation.
	 *
	 * @param string $operation Operation suffix.
	 * @param int    $account_id Account id.
	 * @param int    $at         Earliest run time.
	 * @param bool   $watchdog   Whether this is a recovery action.
	 * @return void
	 */
	private function queue_at( string $operation, int $account_id, int $at, bool $watchdog ): void {
		$hook  = $this->names->hook( $operation );
		$args  = $watchdog ? [ $account_id, 'watchdog' ] : [ $account_id ];
		$group = $this->names->group();
		$pending = as_get_scheduled_actions(
			[
				'hook'     => $hook,
				'args'     => $args,
				'group'    => $group,
				'status'   => 'pending',
				'per_page' => 1,
				'orderby'  => 'date',
				'order'    => 'ASC',
			]
		);

		foreach ( $pending as $action ) {
			$date = $action->get_schedule()->get_date();
			if ( null !== $date && $date->getTimestamp() <= $at ) {
				return;
			}
		}

		if ( ! as_schedule_single_action( $at, $hook, $args, $group ) ) {
			throw new \RuntimeException( 'Cannot schedule the catalogue file job: ' . $operation );
		}
	}

	/**
	 * Removes the crash-recovery action once a step has checkpointed or finished.
	 *
	 * @since 2.1.56
	 *
	 * @param int $account_id Account id.
	 * @return void
	 */
	public function cancel_watchdog( int $account_id ): void {
		as_unschedule_all_actions( $this->names->hook( 'feed_build' ), [ $account_id, 'watchdog' ], $this->names->group() );
	}

	/**
	 * Removes recovery actions after a refresh has checkpointed.
	 *
	 * @since 2.1.57
	 * @param int $account_id Account id.
	 * @return void
	 */
	public function cancel_refresh_watchdog( int $account_id ): void {
		as_unschedule_all_actions( $this->names->hook( 'feed_refresh' ), [ $account_id, 'watchdog' ], $this->names->group() );
	}

	/**
	 * Returns the quiet period after the last submission.
	 *
	 * @since 2.1.56
	 *
	 * @param int $account_id Account id.
	 * @return int Seconds.
	 */
	public function pause( int $account_id ): int {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
		return max( 0, (int) apply_filters( $this->names->hook( 'feed_build_pause' ), 300, $account_id ) );
	}
}
