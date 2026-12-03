<?php
/**
 * The `poll_task` job of a marketplace with its own poll cadence: its interval, «results arrived», one pending poll per task.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Jobs;

use Brain\Monkey\Actions;
use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Framework\Marketplace\Jobs\Job_Gate;
use Woodev\Framework\Marketplace\Jobs\Poll_Task_Runner;
use Woodev\Framework\Marketplace\Ledger\Async_Task;
use Woodev\Tests\Unit\Marketplace\Support\Export_Test_Case;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Scripted_Card_Lifecycle;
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
	 * A poll waiting on the failure ladder is replaced too, not joined by a second one.
	 *
	 * @return void
	 */
	public function test_waking_replaces_a_retry(): void {
		$this->sent();
		$this->scheduler->actions = [];
		$this->export_scheduler()->poll_later( $this->task_id, 3, 900 );

		$this->poll_runner()->wake( $this->account_id );

		$this->assertSame( [ 0 ], $this->delays() );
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
