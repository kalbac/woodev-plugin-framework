<?php
/**
 * The skeleton of the account jobs: gate, claim, work, classify.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Jobs;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Data\Claim_Fence;
use Woodev\Framework\Marketplace\Data\Persistence_Exception;
use Woodev\Framework\Marketplace\Jobs\Account_Job;
use Woodev\Framework\Marketplace\Jobs\Backoff;
use Woodev\Framework\Marketplace\Jobs\Claim_Lost;
use Woodev\Framework\Marketplace\Jobs\Job_Gate;
use Woodev\Framework\Marketplace\Jobs\Remote_Error;
use Woodev\Tests\Unit\Marketplace\Data\Support\Sqlite_Tables;
use Woodev\Tests\Unit\Marketplace\Support\Export_Test_Case;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Fake_Remote_Exception;

/**
 * @covers \Woodev\Framework\Marketplace\Jobs\Account_Job
 */
final class AccountJobTest extends Export_Test_Case {
	private const CONTEXT = 'woodev_fake_seller_import_cards';
	private const PATH    = '/fake/import';
	private const CODE    = 'import_cards_failed';

	/**
	 * Retries asked for: `[ delay, attempt ]`.
	 *
	 * @var array<int,array{0:int,1:int}>
	 */
	private $retries_asked = [];

	/**
	 * The put-offs each retry asked for carried, in the order of {@see self::$retries_asked}.
	 *
	 * @var int[]
	 */
	private $put_offs_asked = [];

	/**
	 * Texts the job gave up with.
	 *
	 * @var string[]
	 */
	private $given_up = [];

	/**
	 * Runs of the work.
	 *
	 * @var int
	 */
	private $worked = 0;

	/**
	 * Resets the recorders.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->retries_asked  = [];
		$this->put_offs_asked = [];
		$this->given_up      = [];
		$this->worked        = 0;
	}

	/**
	 * Builds the skeleton.
	 *
	 * @param string[] $give_up_on   Exceptions the work gives the run up with.
	 * @param int      $max_put_offs Put-offs the job takes before it gives up.
	 * @return Account_Job
	 */
	private function job( array $give_up_on = [], int $max_put_offs = Account_Job::MAX_PUT_OFFS ): Account_Job {
		return new Account_Job( $this->job_gate(), $this->classifier, $this->ring(), [ $this, 'log_line' ], self::PATH, self::CODE, $give_up_on, $max_put_offs );
	}

	/**
	 * Runs a job whose work does what the test says.
	 *
	 * @param callable|null $work     `function ( Account, Claim_Fence ): void`.
	 * @param int           $attempt  Failed attempts so far.
	 * @param string[]      $give_up_on Exceptions the work gives the run up with.
	 * @param int           $put_offs   Waits so far.
	 * @param int           $max_put_offs Put-offs the job takes before it gives up.
	 * @return void
	 */
	private function run_job( ?callable $work = null, int $attempt = 0, array $give_up_on = [], int $put_offs = 0, int $max_put_offs = Account_Job::MAX_PUT_OFFS ): void {
		$this->job( $give_up_on, $max_put_offs )->run(
			$this->account_id,
			self::CONTEXT,
			function ( int $delay, int $failures, int $waits ): bool {
				$this->retries_asked[]  = [ $delay, $failures ];
				$this->put_offs_asked[] = $waits;

				return true;
			},
			function ( string $text ): void {
				$this->given_up[] = $text;
			},
			$attempt,
			$work ?? function (): void {
				++$this->worked;
			},
			$put_offs
		);
	}

	/**
	 * Work that throws.
	 *
	 * @param \Throwable $exception What it throws.
	 * @return callable
	 */
	private function throwing( \Throwable $exception ): callable {
		return static function () use ( $exception ): void {
			throw $exception;
		};
	}

	/**
	 * Rows of the error ring.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function ring_rows(): array {
		return (array) $this->db->get_results( 'SELECT * FROM ' . Sqlite_Tables::table( 'api_errors' ), 'ARRAY_A' );
	}

	/**
	 * A clean run does the work once with the account and a claim, and releases the claim.
	 *
	 * @return void
	 */
	public function test_a_clean_run_works_once_and_releases_the_claim(): void {
		$seen = [];

		$this->run_job(
			function ( Account $account, Claim_Fence $fence ) use ( &$seen ): void {
				$seen = [ $account->id(), $fence ];
			}
		);

		$this->assertSame( $this->account_id, $seen[0] );
		$this->assertInstanceOf( Claim_Fence::class, $seen[1] );
		$this->assertSame( [], $this->retries_asked );
		$this->assertSame( [], $this->given_up );
		$this->assertNotNull( $this->accounts()->claim( $this->account_id, Job_Gate::CLAIM_TTL ), 'the claim was released' );
	}

	/**
	 * A disabled account is not worked and the merchant gets the reason.
	 *
	 * @return void
	 */
	public function test_a_disabled_account_gives_up_without_working(): void {
		$this->accounts()->set_enabled( $this->account_id, false );

		$this->run_job();

		$this->assertSame( 0, $this->worked );
		$this->assertCount( 1, $this->given_up );
		$this->assertSame( [], $this->retries_asked );
	}

	/**
	 * A lapsed licence waits an hour with the same attempt count.
	 *
	 * @return void
	 */
	public function test_a_lapsed_licence_waits_without_working(): void {
		$this->licensed = false;

		$this->run_job( null, 2 );

		$this->assertSame( 0, $this->worked );
		$this->assertSame( [ [ Job_Gate::LICENCE_DELAY, 2 ] ], $this->retries_asked );
		$this->assertSame( [], $this->given_up );
	}

	/**
	 * A busy account retries in thirty seconds with the same attempt count.
	 *
	 * @return void
	 */
	public function test_a_busy_account_retries_soon(): void {
		$this->assertNotNull( $this->accounts()->claim( $this->account_id, Job_Gate::CLAIM_TTL ) );

		$this->run_job( null, 1 );

		$this->assertSame( 0, $this->worked );
		$this->assertSame( [ [ Job_Gate::BUSY_DELAY, 1 ] ], $this->retries_asked );
	}

	/**
	 * A refused credential pauses the account and gives the run up with the marketplace's text.
	 *
	 * @return void
	 */
	public function test_a_refused_key_pauses_the_account(): void {
		$this->run_job( $this->throwing( Fake_Remote_Exception::of( Remote_Error::PAUSE_ACCOUNT, 'key refused' ) ) );

		$this->assertSame( [ $this->account_id ], $this->classifier->refused );
		$this->assertSame( [], $this->retries_asked );
		$this->assertCount( 1, $this->given_up );
		$this->assertStringContainsString( 'fake_pause_account', implode( "\n", $this->log ) );
	}

	/**
	 * A throttle waits as long as asked, at least a second, and is not an attempt.
	 *
	 * @return void
	 */
	public function test_a_throttle_is_not_an_attempt(): void {
		$this->run_job( $this->throwing( Fake_Remote_Exception::of( Remote_Error::THROTTLE, 'slow down', 45 ) ), 2 );
		$this->run_job( $this->throwing( Fake_Remote_Exception::of( Remote_Error::THROTTLE, 'slow down', 0 ) ), 2 );

		$this->assertSame( [ [ 45, 2 ], [ 1, 2 ] ], $this->retries_asked );
		$this->assertSame( [], $this->given_up );
	}

	/**
	 * A throttle counts as a put-off, and the count travels with the retry; the attempt stays as it was.
	 *
	 * @return void
	 */
	public function test_a_throttle_counts_a_put_off_apart_from_the_attempts(): void {
		$throttle = $this->throwing( Fake_Remote_Exception::of( Remote_Error::THROTTLE, 'slow down', 30 ) );

		$this->run_job( $throttle, 1, [], 0 );
		$this->run_job( $throttle, 1, [], 4 );

		$this->assertSame( [ [ 30, 1 ], [ 30, 1 ] ], $this->retries_asked );
		$this->assertSame( [ 1, 5 ], $this->put_offs_asked );
	}

	/**
	 * A sustained 429 stops at the ceiling: the retry is asked for MAX_PUT_OFFS times, the next run gives up with a text.
	 *
	 * @return void
	 */
	public function test_a_sustained_throttle_gives_up_at_the_ceiling(): void {
		$throttle = $this->throwing( Fake_Remote_Exception::of( Remote_Error::THROTTLE, 'slow down', 30 ) );
		$put_offs = 0;

		for ( $run = 0; $run < Account_Job::MAX_PUT_OFFS + 5 && [] === $this->given_up; ++$run ) {
			$this->run_job( $throttle, 0, [], $put_offs );
			$put_offs = (int) end( $this->put_offs_asked );
		}

		$this->assertCount( Account_Job::MAX_PUT_OFFS, $this->retries_asked );
		$this->assertCount( 1, $this->given_up );
		$this->assertStringContainsString( 'put off ' . Account_Job::MAX_PUT_OFFS . ' times', implode( "\n", $this->log ) );
	}

	/**
	 * Work that reported progress before the wait starts the count again; the same wait without progress is given up at the ceiling.
	 *
	 * @return void
	 */
	public function test_progress_before_a_wait_starts_the_count_again(): void {
		$job      = $this->job();
		$throttle = Fake_Remote_Exception::of( Remote_Error::THROTTLE, 'slow down', 30 );
		$retry    = function ( int $delay, int $failures, int $waits ): bool {
			$this->put_offs_asked[] = $waits;

			return true;
		};
		$give_up  = function ( string $text ): void {
			$this->given_up[] = $text;
		};

		$job->run(
			$this->account_id,
			self::CONTEXT,
			$retry,
			$give_up,
			0,
			function () use ( $job, $throttle ): void {
				$job->made_progress();

				throw $throttle;
			},
			Account_Job::MAX_PUT_OFFS
		);

		$this->assertSame( [ 1 ], $this->put_offs_asked );
		$this->assertSame( [], $this->given_up );

		$this->run_job( $this->throwing( $throttle ), 0, [], Account_Job::MAX_PUT_OFFS );

		$this->assertSame( [ 1 ], $this->put_offs_asked, 'no progress, no further wait' );
		$this->assertCount( 1, $this->given_up );
	}

	/**
	 * A licence that stays lapsed ends the same way: waits count against the same ceiling.
	 *
	 * @return void
	 */
	public function test_a_wait_for_the_licence_gives_up_at_the_ceiling(): void {
		$this->licensed = false;

		$this->run_job( null, 0, [], 2, 3 );

		$this->assertSame( [ 3 ], $this->put_offs_asked );
		$this->assertSame( [], $this->given_up );

		$this->run_job( null, 0, [], 3, 3 );

		$this->assertCount( 1, $this->retries_asked, 'no further wait' );
		$this->assertCount( 1, $this->given_up );
		$this->assertSame( 0, $this->worked );
	}

	/**
	 * A job that waited and then got through still works: waits alone never block it.
	 *
	 * @return void
	 */
	public function test_a_job_that_waited_still_works_when_the_wait_is_over(): void {
		$this->run_job( null, 0, [], Account_Job::MAX_PUT_OFFS - 1 );

		$this->assertSame( 1, $this->worked );
		$this->assertSame( [], $this->retries_asked );
		$this->assertSame( [], $this->given_up );
	}

	/**
	 * A failed attempt and a busy account carry the put-offs along without adding to them, and a spent ceiling does not stop a retry.
	 *
	 * @return void
	 */
	public function test_failures_and_a_busy_account_carry_the_put_offs_unchanged(): void {
		$this->run_job( $this->throwing( Fake_Remote_Exception::of( Remote_Error::RETRY, 'HTTP 503' ) ), 0, [], Account_Job::MAX_PUT_OFFS );

		$this->assertSame( [ Account_Job::MAX_PUT_OFFS ], $this->put_offs_asked );
		$this->assertSame( [], $this->given_up );

		$this->assertNotNull( $this->accounts()->claim( $this->account_id, Job_Gate::CLAIM_TTL ) );
		$this->run_job( null, 0, [], Account_Job::MAX_PUT_OFFS );

		$this->assertSame( [ Account_Job::MAX_PUT_OFFS, Account_Job::MAX_PUT_OFFS ], $this->put_offs_asked );
		$this->assertSame( [], $this->given_up );
	}

	/**
	 * A server error retries on the ladder, then gives up after MAX_ATTEMPTS.
	 *
	 * @return void
	 */
	public function test_a_server_error_retries_on_the_ladder_then_gives_up(): void {
		$this->run_job( $this->throwing( Fake_Remote_Exception::of( Remote_Error::RETRY, 'HTTP 503' ) ), 0 );

		$this->assertSame( [ [ Backoff::seconds_after( 1 ), 1 ] ], $this->retries_asked );
		$this->assertSame( [], $this->given_up );

		$this->run_job( $this->throwing( Fake_Remote_Exception::of( Remote_Error::RETRY, 'HTTP 503' ) ), Account_Job::MAX_ATTEMPTS - 1 );

		$this->assertCount( 1, $this->retries_asked, 'no further retry' );
		$this->assertSame( [ 'fake_retry: HTTP 503' ], $this->given_up );
	}

	/**
	 * A refusal nothing can fix gives the run up with the marketplace's text.
	 *
	 * @return void
	 */
	public function test_any_other_refusal_gives_up(): void {
		$this->run_job( $this->throwing( Fake_Remote_Exception::of( Remote_Error::FAIL, 'not allowed' ) ) );

		$this->assertSame( [], $this->retries_asked );
		$this->assertSame( [ 'fake_fail: not allowed' ], $this->given_up );
	}

	/**
	 * An exception nobody classified is recorded, not thrown, and the claim is released.
	 *
	 * @return void
	 */
	public function test_an_unexpected_exception_is_recorded_not_thrown(): void {
		$this->run_job( $this->throwing( new \RuntimeException( 'boom' ) ) );

		$this->assertCount( 1, $this->given_up );
		$this->assertStringContainsString( 'boom', $this->given_up[0] );
		$this->assertStringContainsString( 'RuntimeException: boom', implode( "\n", $this->log ) );
		$this->assertNotNull( $this->accounts()->claim( $this->account_id, Job_Gate::CLAIM_TTL ), 'the claim was released' );
	}

	/**
	 * An exception the job names gives the run up with its own message, whatever the classifier thinks of it.
	 *
	 * @return void
	 */
	public function test_a_named_give_up_exception_ends_the_run_with_its_message(): void {
		$this->run_job( $this->throwing( new \DomainException( 'not trusted' ) ), 0, [ \DomainException::class ] );

		$this->assertSame( [ 'not trusted' ], $this->given_up );
		$this->assertSame( [], $this->retries_asked );

		$this->given_up = [];

		$this->run_job( $this->throwing( new \DomainException( 'not trusted' ) ) );

		$this->assertStringContainsString( 'not trusted', $this->given_up[0] );
		$this->assertNotSame( 'not trusted', $this->given_up[0], 'unnamed, it is an unexpected failure with the generic text' );
	}

	/**
	 * A database failure gives the run up without the database's text, which goes to the error ring and the log.
	 *
	 * @dataProvider give_up_lists
	 *
	 * @param string[] $give_up_on Exceptions the job names.
	 * @return void
	 */
	public function test_a_database_failure_is_logged_and_not_shown_to_the_merchant( array $give_up_on ): void {
		$this->run_job( $this->throwing( Persistence_Exception::read( 'a product link', 'MySQL server has gone away' ) ), 0, $give_up_on );

		$this->assertCount( 1, $this->given_up );
		$this->assertStringContainsString( 'Сайт не смог сохранить или прочитать данные.', $this->given_up[0] );
		$this->assertStringNotContainsString( 'MySQL', $this->given_up[0] );
		$this->assertStringNotContainsString( 'product link', $this->given_up[0] );
		$this->assertStringContainsString( 'MySQL server has gone away', implode( "\n", $this->log ) );
		$this->assertStringContainsString( 'MySQL server has gone away', (string) $this->ring_rows()[0]['message'] );
	}

	/**
	 * An unnamed database failure, and one a job names as a reason to give up.
	 *
	 * @return array<string,array{0:string[]}>
	 */
	public static function give_up_lists(): array {
		return [
			'unexpected' => [ [] ],
			'named'      => [ [ Persistence_Exception::class ] ],
		];
	}

	/**
	 * A failed run records its give-up while the claim is still its own, and is handed the claim; a job that gives up before taking
	 * one gets none (#2178).
	 *
	 * @return void
	 */
	public function test_a_failed_run_gives_up_before_releasing_its_claim(): void {
		$seen    = [];
		$give_up = function ( string $text, ?Claim_Fence $fence = null ) use ( &$seen ): void {
			$seen[] = null === $fence ? null : $this->job_gate()->still_holds( $this->account_id, $fence );
		};
		$retry   = static function (): bool {
			return true;
		};

		$this->job()->run( $this->account_id, self::CONTEXT, $retry, $give_up, 0, $this->throwing( new \RuntimeException( 'boom' ) ) );
		$this->job()->run( 999999, self::CONTEXT, $retry, $give_up, 0, $this->throwing( new \RuntimeException( 'unused' ) ) );

		$this->assertSame( [ true, null ], $seen );
		$this->assertNotNull( $this->job_gate()->claim( $this->account_id ), 'the claim was released afterwards' );
	}

	/**
	 * A give-up that cannot be recorded is logged, and not repeated without the claim.
	 *
	 * @return void
	 */
	public function test_a_give_up_that_cannot_be_recorded_is_not_repeated(): void {
		$calls = 0;

		$this->job()->run(
			$this->account_id,
			self::CONTEXT,
			static function (): bool {
				return true;
			},
			static function () use ( &$calls ): void {
				++$calls;

				throw new \RuntimeException( 'the database is gone' );
			},
			0,
			$this->throwing( new \RuntimeException( 'boom' ) )
		);

		$this->assertSame( 1, $calls );
		$this->assertNotNull( $this->job_gate()->claim( $this->account_id ) );
	}

	/**
	 * A lost claim retries soon and records nothing for the merchant.
	 *
	 * @return void
	 */
	public function test_a_lost_claim_retries_without_a_verdict(): void {
		$this->run_job( $this->throwing( new Claim_Lost( 'taken' ) ), 1 );

		$this->assertSame( [ [ Job_Gate::BUSY_DELAY, 1 ] ], $this->retries_asked );
		$this->assertSame( [], $this->given_up );
	}

	/**
	 * The ring names the path and the code the job was built with.
	 *
	 * @return void
	 */
	public function test_the_ring_carries_the_jobs_path_and_code(): void {
		$this->run_job( $this->throwing( new \RuntimeException( 'boom' ) ) );

		$rows = $this->ring_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( self::PATH, $rows[0]['path'] );
		$this->assertSame( self::CODE, $rows[0]['code'] );
		$this->assertSame( self::CONTEXT, $rows[0]['context'] );
	}

	/**
	 * `hold()` passes while the claim is ours and throws once another run took it.
	 *
	 * @return void
	 */
	public function test_hold_throws_when_the_claim_was_taken_over(): void {
		$job    = $this->job();
		$thrown = null;

		$this->run_job(
			function ( Account $account, Claim_Fence $fence ) use ( $job, &$thrown ): void {
				$job->hold( $this->account_id, $fence );
				++$this->worked;

				$this->db->update(
					Sqlite_Tables::table( 'accounts' ),
					[
						'claim_token' => 'another-run',
						'claim_until' => '2100-01-01 00:00:00',
					],
					[ 'account_id' => $account->id() ]
				);

				try {
					$job->hold( $this->account_id, $fence );
				} catch ( Claim_Lost $e ) {
					$thrown = $e;
				}
			}
		);

		$this->assertSame( 1, $this->worked, 'the first hold passed' );
		$this->assertInstanceOf( Claim_Lost::class, $thrown );
	}
}
