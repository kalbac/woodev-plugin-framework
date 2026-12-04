<?php
/**
 * The daily question about the parts of every account.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Jobs;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Data\Wpdb_Account_Store;
use Woodev\Framework\Marketplace\Diagnostics\Api_Error_Ring;

defined( 'ABSPATH' ) || exit;

/**
 * Once a day every enabled account asks the marketplace which parts of its access are open ({@see Part_Check}), so a part that
 * turns available starts working without a reconnect. The question runs in the {@see Account_Job} skeleton, so the licence, the
 * account pause and the claim hold it back as they hold every job, a refused key pauses the account, a throttle is waited out
 * and a passing failure is tried again on the {@see Backoff} ladder up to {@see Account_Job::MAX_ATTEMPTS}; the next day asks
 * again whatever happened. A hold another question left ({@see Part_Check::seconds_left()}) is waited out first.
 *
 * @since 2.1.37
 */
final class Check_Parts_Runner {
	private const HOOK            = 'check_parts';
	private const CHECK_TRANSIENT = 'check_parts_scheduled';
	private const FAILURE_CODE    = 'check_parts_failed';

	/**
	 * Job names.
	 *
	 * @var Job_Names
	 */
	private $names;

	/**
	 * The job skeleton.
	 *
	 * @var Account_Job
	 */
	private $job;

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
	 * Writes a line to the error log.
	 *
	 * @var callable
	 */
	private $log_error;

	/**
	 * Creates the runner.
	 *
	 * @since 2.1.37
	 *
	 * @param Job_Names          $names          Job names.
	 * @param Account_Job        $job            The job skeleton, made by {@see self::job()}.
	 * @param Wpdb_Account_Store $accounts       Accounts.
	 * @param string             $marketplace_id Adapter id.
	 * @param Part_Check         $check          The question.
	 * @param callable           $log_error      `function ( string $line ): void`.
	 */
	public function __construct( Job_Names $names, Account_Job $job, Wpdb_Account_Store $accounts, string $marketplace_id, Part_Check $check, callable $log_error ) {
		$this->names          = $names;
		$this->job            = $job;
		$this->accounts       = $accounts;
		$this->marketplace_id = $marketplace_id;
		$this->check          = $check;
		$this->log_error      = $log_error;
	}

	/**
	 * Makes the job skeleton of this runner.
	 *
	 * @since 2.1.37
	 *
	 * @param Job_Gate         $gate       Job gate.
	 * @param Error_Classifier $classifier Error classifier of the adapter.
	 * @param Api_Error_Ring   $ring       Error ring.
	 * @param callable         $log_error  `function ( string $line ): void`.
	 * @return Account_Job
	 */
	public static function job( Job_Gate $gate, Error_Classifier $classifier, Api_Error_Ring $ring, callable $log_error ): Account_Job {
		return new Account_Job( $gate, $classifier, $ring, $log_error, '', self::FAILURE_CODE );
	}

	/**
	 * Hooks the job and its schedule.
	 *
	 * @since 2.1.37
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( $this->hook(), [ $this, 'run' ], 10, 3 );
		add_action( 'action_scheduler_init', [ $this, 'ensure_schedules' ] );
	}

	/**
	 * The hook of the job.
	 *
	 * @since 2.1.37
	 *
	 * @return string
	 */
	public function hook(): string {
		return $this->names->hook( self::HOOK );
	}

	/**
	 * Asks about one account.
	 *
	 * @since 2.1.37
	 *
	 * @param mixed $account_id Account id.
	 * @param mixed $attempt    Failed attempts so far.
	 * @param mixed $put_offs   Waits so far.
	 * @return void
	 */
	public function run( $account_id = 0, $attempt = 0, $put_offs = 0 ): void {
		$account_id = (int) $account_id;
		$attempt    = (int) $attempt;
		$put_offs   = (int) $put_offs;

		$retry = function ( int $delay, int $attempt, int $put_offs ) use ( $account_id ): bool {
			return $this->schedule( $account_id, $delay, $attempt, $put_offs );
		};

		$this->job->run(
			$account_id,
			$this->hook(),
			$retry,
			static function (): void {
			}, // The skeleton records every failure; the daily action asks again.
			$attempt,
			function ( Account $account ) use ( $attempt, $put_offs, $retry ): void {
				$this->ask( $account, $attempt, $put_offs, $retry );
			},
			$put_offs
		);
	}

	/**
	 * Asks unless the question is held back, and schedules what a held or half-answered question still owes.
	 *
	 * @param Account  $account  Account.
	 * @param int      $attempt  Failed attempts so far.
	 * @param int      $put_offs Waits so far.
	 * @param callable $retry    `function ( int $delay, int $attempt, int $put_offs ): bool`.
	 * @return void
	 */
	private function ask( Account $account, int $attempt, int $put_offs, callable $retry ): void {
		$held = $this->check->seconds_left( $account );

		if ( $held > 0 ) {
			if ( $put_offs < Account_Job::MAX_PUT_OFFS ) {
				$retry( $held, $attempt, $put_offs + 1 );
			}
			return;
		}

		$this->check->run( $account );

		$owed = $this->check->seconds_left( $account );

		if ( $owed > 0 && $attempt + 1 < Account_Job::MAX_ATTEMPTS ) {
			$retry( max( $owed, Backoff::seconds_after( $attempt + 1 ) ), $attempt + 1, $put_offs );
		}
	}

	/**
	 * Schedules one more question about an account.
	 *
	 * @param int $account_id Account id.
	 * @param int $delay      Seconds to wait.
	 * @param int $attempt    Failed attempts so far.
	 * @param int $put_offs   Waits so far.
	 * @return bool
	 */
	private function schedule( int $account_id, int $delay, int $attempt, int $put_offs ): bool {
		return (bool) as_schedule_single_action( time() + $delay, $this->hook(), [ $account_id, $attempt, $put_offs ], $this->names->group() );
	}

	/**
	 * Makes sure every enabled account has its daily question, the first one at once; checked at most once an hour.
	 *
	 * @since 2.1.37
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
