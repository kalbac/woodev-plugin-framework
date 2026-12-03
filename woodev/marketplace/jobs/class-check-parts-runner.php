<?php
/**
 * The daily question about the parts of every account.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Jobs;

use Woodev\Framework\Marketplace\Data\Wpdb_Account_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Once a day every enabled account asks the marketplace which parts of its access are open ({@see Part_Check}), so a part that
 * turns available starts working without a reconnect. The licence and the account pause hold the question back, as they hold
 * every job; a refused key pauses the account; any other failure is logged and the next day asks again.
 *
 * @since 2.1.36
 */
final class Check_Parts_Runner {
	private const HOOK            = 'check_parts';
	private const CHECK_TRANSIENT = 'check_parts_scheduled';

	/**
	 * Job names.
	 *
	 * @var Job_Names
	 */
	private $names;

	/**
	 * Job gate.
	 *
	 * @var Job_Gate
	 */
	private $gate;

	/**
	 * Accounts.
	 *
	 * @var Wpdb_Account_Store
	 */
	private $accounts;

	/**
	 * Adapter id.
	 *
	 * @var string
	 */
	private $marketplace_id;

	/**
	 * The question.
	 *
	 * @var Part_Check
	 */
	private $check;

	/**
	 * Error classifier of the adapter.
	 *
	 * @var Error_Classifier
	 */
	private $classifier;

	/**
	 * Writes a line to the error log.
	 *
	 * @var callable
	 */
	private $log_error;

	/**
	 * Creates the runner.
	 *
	 * @since 2.1.36
	 *
	 * @param Job_Names          $names          Job names.
	 * @param Job_Gate           $gate           Job gate.
	 * @param Wpdb_Account_Store $accounts       Accounts.
	 * @param string             $marketplace_id Adapter id.
	 * @param Part_Check         $check          The question.
	 * @param Error_Classifier   $classifier     Error classifier of the adapter.
	 * @param callable           $log_error      `function ( string $line ): void`.
	 */
	public function __construct( Job_Names $names, Job_Gate $gate, Wpdb_Account_Store $accounts, string $marketplace_id, Part_Check $check, Error_Classifier $classifier, callable $log_error ) {
		$this->names          = $names;
		$this->gate           = $gate;
		$this->accounts       = $accounts;
		$this->marketplace_id = $marketplace_id;
		$this->check          = $check;
		$this->classifier     = $classifier;
		$this->log_error      = $log_error;
	}

	/**
	 * Hooks the job and its schedule.
	 *
	 * @since 2.1.36
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( $this->hook(), [ $this, 'run' ] );
		add_action( 'action_scheduler_init', [ $this, 'ensure_schedules' ] );
	}

	/**
	 * The hook of the job.
	 *
	 * @since 2.1.36
	 *
	 * @return string
	 */
	public function hook(): string {
		return $this->names->hook( self::HOOK );
	}

	/**
	 * Asks about one account.
	 *
	 * @since 2.1.36
	 *
	 * @param mixed $account_id Account id.
	 * @return void
	 */
	public function run( $account_id = 0 ): void {
		list( $account, $wait ) = $this->gate->check( (int) $account_id );

		if ( null === $account || $wait > 0 ) {
			return;
		}

		try {
			$this->check->run( $account );
		} catch ( \Throwable $thrown ) {
			$error = $this->classifier->classify( $thrown );

			if ( null !== $error && $error->is( Remote_Error::PAUSE_ACCOUNT ) ) {
				$this->gate->pause()->apply( $account, $error );
			}

			call_user_func( $this->log_error, 'check_parts: account ' . $account->id() . ': ' . ( null === $error ? get_class( $thrown ) . ': ' . $thrown->getMessage() : $error->describe() ) );
		}
	}

	/**
	 * Makes sure every enabled account has its daily question, the first one at once; checked at most once an hour.
	 *
	 * @since 2.1.36
	 *
	 * @return void
	 */
	public function ensure_schedules(): void {
		$transient = $this->names->hook( self::CHECK_TRANSIENT );

		if ( false !== get_transient( $transient ) ) {
			return;
		}

		set_transient( $transient, '1', HOUR_IN_SECONDS );

		try {
			foreach ( $this->accounts->all( $this->marketplace_id, true ) as $account ) {
				if ( ! as_has_scheduled_action( $this->hook(), [ $account->id() ], $this->names->group() ) ) {
					as_schedule_recurring_action( time(), DAY_IN_SECONDS, $this->hook(), [ $account->id() ], $this->names->group() );
				}
			}
		} catch ( \Throwable $e ) {
			call_user_func( $this->log_error, 'check_parts could not be scheduled: ' . $e->getMessage() );
		}
	}
}
