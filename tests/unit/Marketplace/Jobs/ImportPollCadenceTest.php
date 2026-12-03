<?php
/**
 * The `poll_task` job of a marketplace with its own poll cadence: its interval, «results arrived», one pending poll per task.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Jobs;

use Brain\Monkey\Actions;
use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Framework\Marketplace\Jobs\Backoff;
use Woodev\Framework\Marketplace\Jobs\Job_Gate;
use Woodev\Framework\Marketplace\Jobs\Poll_Task_Runner;
use Woodev\Framework\Marketplace\Jobs\Remote_Error;
use Woodev\Framework\Marketplace\Ledger\Async_Task;
use Woodev\Tests\Unit\Marketplace\Support\Export_Test_Case;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Fake_Remote_Exception;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Scripted_Card_Lifecycle;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Scripted_Scheduled_Article_Lifecycle;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Scripted_Scheduled_Lifecycle;

/**
 * @covers \Woodev\Framework\Marketplace\Jobs\Poll_Task_Runner
 * @covers \Woodev\Framework\Marketplace\Jobs\Export_Batch_Runner
 * @covers \Woodev\Framework\Marketplace\Jobs\Export_Scheduler
 */
final class ImportPollCadenceTest extends Export_Test_Case {
	private const POLL    = 'woodev_fake_seller_poll_task';
	private const ARRIVED = 'woodev_fake_seller_import_results_arrived';

	/**
	 * Task of the link the test sent.
	 *
	 * @var int
	 */
	private $task_id = 0;

	/**
	 * Gives the marketplace its own cadence.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->lifecycle = new Scripted_Scheduled_Lifecycle();
	}

	/**
	 * The first poll and every later one follow the adapter's interval, in the first ten minutes and after them.
	 *
	 * @return void
	 */
	public function test_a_slow_marketplace_is_polled_by_its_cadence(): void {
		$this->sent();

		$this->assertSame( [ 3600 ], $this->delays(), 'first poll' );

		$this->run_due_poll();
		$this->assertSame( [ 3600 ], $this->delays(), 'inside the fast period' );

		$this->now += 3600;
		$this->run_due_poll();
		$this->assertSame( [ 3600 ], $this->delays(), 'after the fast period' );
	}

	/**
	 * «Results arrived» replaces the waiting poll with one due now.
	 *
	 * @return void
	 */
	public function test_results_arrived_wakes_an_open_task(): void {
		$this->sent();

		$this->poll_runner()->wake( $this->account_id );

		$this->assertSame( [ 0 ], $this->delays() );
		$this->assertSame( [ $this->task_id, 0 ], $this->scheduler->of( self::POLL )[0]['args'] );
	}

	/**
	 * Signals repeated while the calls fail neither bring a retry forward nor restart the ladder: the fifth failure gives up.
	 *
	 * @return void
	 */
	public function test_repeated_signals_keep_the_backoff_and_the_failure_cap(): void {
		$this->sent();

		for ( $attempt = 1; $attempt < Poll_Task_Runner::MAX_ATTEMPTS; $attempt++ ) {
			$this->fail_next_read();
			$this->run_due_poll();
			$this->poll_runner()->wake( $this->account_id );

			$this->assertSame( [ Backoff::seconds_after( $attempt ) ], $this->delays() );
			$this->assertSame( [ $this->task_id, $attempt ], $this->scheduler->of( self::POLL )[0]['args'] );

			$this->now += Backoff::seconds_after( $attempt );
		}

		$this->fail_next_read();
		$this->run_due_poll();

		$this->assertSame( Async_Task::STATUS_FAILED, $this->ledger()->get( $this->task_id )->status() );
		$this->assertCount( Poll_Task_Runner::MAX_ATTEMPTS, $this->lifecycle->reads );
	}

	/**
	 * A throttle wait stands against a signal, and against a poll that comes early: nothing is asked before it ends.
	 *
	 * @return void
	 */
	public function test_a_throttle_wait_is_not_cut_short(): void {
		$this->sent();
		$this->lifecycle->failure = Fake_Remote_Exception::of( Remote_Error::THROTTLE, 'slow down', 600 );
		$this->run_due_poll();
		$this->now += 100;

		$this->poll_runner()->wake( $this->account_id );
		$this->assertSame( [ 600 ], $this->delays(), 'the retry still waits' );

		$this->lifecycle->reads = [];
		$this->run_due_poll();

		$this->assertSame( [], $this->lifecycle->reads );
		$this->assertSame( [ 500 ], $this->delays() );
	}

	/**
	 * A signal during a run that then fails leaves the failure's retry, and a woken run that was already under way keeps it.
	 *
	 * @return void
	 */
	public function test_a_signal_during_a_failing_run_keeps_the_ladder(): void {
		$this->sent();
		$this->scheduler->start_running( self::POLL );
		$this->poll_runner()->wake( $this->account_id );
		$this->forget_running();
		$this->fail_next_read();

		$this->poll_runner()->run( $this->task_id, 0 );
		$this->assertSame( [ Backoff::seconds_after( 1 ) ], $this->delays() );

		$this->lifecycle->reads   = [];
		$this->scheduler->actions = [];
		$this->poll_runner()->run( $this->task_id, 0 );

		$this->assertSame( [], $this->lifecycle->reads );
		$this->assertSame( [ $this->task_id, 1 ], $this->scheduler->of( self::POLL )[0]['args'] );
	}

	/**
	 * A poll that succeeds ends the hold: the next signal wakes the task, and its failures count from one.
	 *
	 * @return void
	 */
	public function test_a_successful_poll_ends_the_hold(): void {
		$this->sent();
		$this->fail_next_read();
		$this->run_due_poll();
		$this->now += Backoff::seconds_after( 1 );
		$this->run_due_poll();

		$this->poll_runner()->wake( $this->account_id );

		$this->assertSame( [ 0 ], $this->delays() );
		$this->assertArrayNotHasKey( Async_Task::RESULT_POLL_HOLD, array_filter( $this->ledger()->get( $this->task_id )->result() ) );
	}

	/**
	 * A read refused while the wait is stored erases nothing the task holds: it stays accepted by its articles, is not taken
	 * for expired, and is retried.
	 *
	 * @return void
	 */
	public function test_a_refused_read_while_storing_a_wait_keeps_the_task_result(): void {
		$this->lifecycle            = new Scripted_Scheduled_Article_Lifecycle();
		$this->gateway->task_number = '';
		$link                       = $this->sent();
		$this->fail_next_read();
		$this->lifecycle->on_read = function (): void {
			$this->refuse_once( 'fail_read', '/^SELECT \* FROM \S*tasks\S* WHERE task_id/' );
		};

		$this->run_due_poll();
		$this->lifecycle->on_read = null;

		$task = $this->ledger()->get( $this->task_id );
		$this->assertTrue( $task->is_accepted_by_articles() );
		$this->assertSame( 'NB-1', $this->ledger()->sent_offer_id( (int) $link->link_id() ) );

		$this->now += Backoff::seconds_after( 1 );
		$this->run_due_poll();

		$this->assertNotSame( Async_Task::STATUS_EXPIRED, $this->ledger()->get( $this->task_id )->status() );
	}

	/**
	 * A wait the database refuses to store still stands against a signal, a throttle's too.
	 *
	 * @dataProvider unstored_waits
	 *
	 * @param string   $consequence Consequence of the refused call.
	 * @param int|null $retry_after Seconds the marketplace asks for.
	 * @param int      $delay       Delay of the retry.
	 * @return void
	 */
	public function test_a_wait_that_could_not_be_stored_survives_a_signal( string $consequence, ?int $retry_after, int $delay ): void {
		$this->sent();
		$this->lifecycle->failure = Fake_Remote_Exception::of( $consequence, 'refused', $retry_after );
		$this->lifecycle->on_read = function (): void {
			$this->refuse_once( 'fail_query', '/^UPDATE \S*tasks\S* SET "result"/' );
		};

		$this->run_due_poll();
		$this->poll_runner()->wake( $this->account_id );

		$this->assertSame( [ $delay ], $this->delays() );
		$this->assertSame( [ $this->task_id, 1 ], $this->scheduler->of( self::POLL )[0]['args'] );
	}

	/**
	 * Refused calls whose wait is then not stored.
	 *
	 * @return array<string,array{0:string,1:int|null,2:int}>
	 */
	public function unstored_waits(): array {
		return [
			'failure'  => [ Remote_Error::FAIL, null, 60 ],
			'throttle' => [ Remote_Error::THROTTLE, 600, 600 ],
		];
	}

	/**
	 * A task that cannot be read under the claim is not polled, and its waiting retry stands.
	 *
	 * @return void
	 */
	public function test_a_task_unread_under_the_claim_asks_nothing(): void {
		$this->sent();
		$this->scheduler->actions = [];
		$this->export_scheduler()->poll_later( $this->task_id, 3, 900 );
		$reads                    = 0;
		$this->db->fail_read      = static function ( string $query ) use ( &$reads ): bool {
			return 1 === preg_match( '/^SELECT \* FROM \S*tasks\S* WHERE task_id/', $query ) && 2 === ++$reads;
		};

		$this->poll_runner()->run( $this->task_id, 0 );

		$this->assertSame( [], $this->lifecycle->reads );
		$this->assertSame( [ 900 ], $this->delays() );
	}

	/**
	 * Two requests signalling at once leave one poll: the second cannot change the queue between the first one's cancel and
	 * its insert.
	 *
	 * @return void
	 */
	public function test_concurrent_signals_leave_one_pending_poll(): void {
		$this->sent();
		$this->scheduler->before_next_add = function (): void {
			$this->poll_runner()->wake( $this->account_id );
		};

		$this->poll_runner()->wake( $this->account_id );

		$this->assertSame( [ 0 ], $this->delays() );
		$this->assertSame( [], $this->poll_lock->held );
	}

	/**
	 * Another account's signal and a task the marketplace has not accepted yet wake nothing.
	 *
	 * @return void
	 */
	public function test_waking_leaves_other_accounts_and_unsent_tasks_alone(): void {
		$this->sent();

		$this->poll_runner()->wake( $this->account_id + 1 );
		$this->assertSame( [ 3600 ], $this->delays() );

		$product = $this->add_product( [ 'sku' => 'NB-2' ] );
		$this->service()->enqueue( $this->account_now(), [ $product->get_id() ] );
		$unsent = $this->ledger()->open( new Async_Task( $this->account_id, Async_Task::KIND_IMPORT ), [] );
		$this->links()->claim_for_task( $unsent, [ (int) $this->link_of( (int) $product->get_id() )->link_id() ] );

		$this->poll_runner()->wake( $this->account_id );

		foreach ( $this->scheduler->of( self::POLL ) as $poll ) {
			$this->assertNotSame( $unsent, $poll['args'][0] );
		}
	}

	/**
	 * A signal that arrives while the task is being polled survives that run, which adds no second chain.
	 *
	 * @return void
	 */
	public function test_a_signal_during_a_run_is_not_lost(): void {
		$this->sent();
		$this->scheduler->start_running( self::POLL );
		$this->poll_runner()->wake( $this->account_id );
		$this->forget_running();

		$this->poll_runner()->run( $this->task_id, 0 );

		$this->assertSame( [ 0 ], $this->delays() );
	}

	/**
	 * A woken run that finds the account busy tries again soon, in place of the poll waiting a whole interval.
	 *
	 * @return void
	 */
	public function test_a_busy_account_leaves_one_early_poll(): void {
		$this->sent();
		$this->job_gate()->claim( $this->account_id );

		$this->poll_runner()->run( $this->task_id, 0 );

		$this->assertSame( [ Job_Gate::BUSY_DELAY ], $this->delays() );
	}

	/**
	 * With an interval longer than the sweep's window the sweep adds no poll beside the waiting one, and restores a lost one.
	 *
	 * @return void
	 */
	public function test_the_sweep_adds_no_second_poll(): void {
		$this->sent();
		$this->now += Poll_Task_Runner::STALE_AFTER + 1;

		$this->poll_runner()->run( Poll_Task_Runner::SWEEP_TASK, 0 );
		$this->assertSame( [ 3600 ], $this->delays() );

		$this->scheduler->actions = [];
		$this->now               += Poll_Task_Runner::STALE_AFTER + 1;
		$this->poll_runner()->run( Poll_Task_Runner::SWEEP_TASK, 0 );

		$this->assertSame( [ 0 ], $this->delays() );
	}

	/**
	 * Only an adapter with its own cadence listens for the signal; the others keep their polls.
	 *
	 * @return void
	 */
	public function test_only_a_marketplace_with_a_cadence_listens(): void {
		Actions\expectAdded( self::ARRIVED )->once();
		$this->poll_runner()->register();

		$this->lifecycle = new Scripted_Card_Lifecycle();
		$this->sent();
		$this->poll_runner()->register();
		$this->poll_runner()->wake( $this->account_id );

		$this->assertSame( [ 60 ], $this->delays() );
	}

	/**
	 * Sends a link through the export job, so it is `submitted` and owns a task with its first poll waiting.
	 *
	 * @return Link_Record
	 */
	private function sent(): Link_Record {
		$product = $this->add_product( [ 'sku' => 'NB-1' ] );
		$this->service()->enqueue( $this->account_now(), [ $product->get_id() ] );
		$link_id = (int) $this->link_of( (int) $product->get_id() )->link_id();

		$this->scheduler->actions = [];
		$this->export_runner()->run( $this->account_id, [ $link_id ], 0 );

		$link          = $this->links()->get( $link_id );
		$this->task_id = (int) $this->task_of( $link );

		return $link;
	}

	/**
	 * Makes the database refuse the next statement that matches.
	 *
	 * @param string $property `fail_read` or `fail_query`.
	 * @param string $pattern  Statement pattern.
	 * @return void
	 */
	private function refuse_once( string $property, string $pattern ): void {
		$this->db->$property = function ( string $query ) use ( $property, $pattern ): bool {
			if ( 1 !== preg_match( $pattern, $query ) ) {
				return false;
			}

			$this->db->$property = null;

			return true;
		};
	}

	/**
	 * Makes the marketplace refuse the next read.
	 *
	 * @return void
	 */
	private function fail_next_read(): void {
		$this->lifecycle->failure = Fake_Remote_Exception::of( Remote_Error::FAIL, 'HTTP 502' );
	}

	/**
	 * Runs the waiting poll as the queue would.
	 *
	 * @return void
	 */
	private function run_due_poll(): void {
		$this->scheduler->start_running( self::POLL );
		$this->poll_runner()->run( $this->task_id, 0 );
		$this->forget_running();
	}

	/**
	 * Drops the running actions, as the queue does when they finish.
	 *
	 * @return void
	 */
	private function forget_running(): void {
		$this->scheduler->actions = array_values(
			array_filter(
				$this->scheduler->actions,
				static function ( array $action ): bool {
					return 'in-progress' !== $action['status'];
				}
			)
		);
	}

	/**
	 * Returns the delays of the waiting polls.
	 *
	 * @return int[]
	 */
	private function delays(): array {
		return array_column( $this->scheduler->of( self::POLL ), 'delay' );
	}
}
