<?php
/**
 * A result that arrives after a task's deadline moves the link to its real state.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Jobs;

use Woodev\Framework\Marketplace\Data\Link_Record;
use Woodev\Framework\Marketplace\Flows\Card_Outcome;
use Woodev\Framework\Marketplace\Flows\Import_Outcome;
use Woodev\Framework\Marketplace\Jobs\Backoff;
use Woodev\Framework\Marketplace\Jobs\Late_Reads;
use Woodev\Framework\Marketplace\Jobs\Poll_Task_Runner;
use Woodev\Framework\Marketplace\Jobs\Remote_Error;
use Woodev\Framework\Marketplace\Ledger\Async_Task;
use Woodev\Framework\Marketplace\Ledger\Task_Ledger;
use Woodev\Tests\Unit\Marketplace\Support\Export_Test_Case;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Fake_Remote_Exception;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Scripted_Article_Lifecycle;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Scripted_Scheduled_Article_Lifecycle;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Scripted_Scheduled_Lifecycle;

/**
 * @covers \Woodev\Framework\Marketplace\Jobs\Poll_Task_Runner
 * @covers \Woodev\Framework\Marketplace\Jobs\Late_Reads
 * @covers \Woodev\Framework\Marketplace\Data\Wpdb_Link_Store
 */
final class LateImportReportTest extends Export_Test_Case {
	private const POLL = 'woodev_fake_seller_poll_task';

	/**
	 * Task of the link the test sent.
	 *
	 * @var int
	 */
	private $task_id = 0;

	/**
	 * A marketplace that gives no task number and reports on its own clock.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->lifecycle            = new Scripted_Scheduled_Article_Lifecycle();
		$this->gateway->task_number = '';
	}

	/**
	 * A success reported after the task expired imports the link and goes on to its card.
	 *
	 * @return void
	 */
	public function test_a_late_success_creates_the_expired_link(): void {
		$link = $this->expired();

		$this->lifecycle->import = [ 'NB-1' => $this->imported() ];
		$this->lifecycle->cards  = [ 'c-1' => $this->card( Link_Record::STATE_CREATED, true, false ) ];
		$this->results_arrive();

		$this->assertSame( Link_Record::STATE_CREATED, $this->state_of( $link ) );
		$this->assertSame( '', $this->error_of( $link ) );
		$this->assertSame( [ (int) $link->link_id() ], $this->seeded );
		$this->assertSame( Task_Ledger::ITEM_IMPORTED, $this->ledger()->items( $this->task_id )[ (int) $link->link_id() ]['status'] );
		$this->assertSame( Async_Task::STATUS_EXPIRED, $this->ledger()->get( $this->task_id )->status(), 'the task keeps its history' );
		$this->assertSame( [], $this->scheduler->of( self::POLL ), 'nothing left to ask' );
	}

	/**
	 * A refusal reported late replaces «no result» with the marketplace's words, and the link is not asked about again.
	 *
	 * @return void
	 */
	public function test_a_late_refusal_gives_the_link_its_real_error(): void {
		$link = $this->expired();

		$this->lifecycle->import = [ 'NB-1' => new Import_Outcome( true, Link_Record::STATE_FAILED, Task_Ledger::ITEM_FAILED, 'wrong_brand', 'no such brand' ) ];
		$this->results_arrive();

		$this->assertSame( Link_Record::STATE_FAILED, $this->state_of( $link ) );
		$this->assertSame( 'wrong_brand', $this->error_of( $link ) );

		$this->poll_runner()->wake( $this->account_id );
		$this->assertSame( [], $this->scheduler->of( self::POLL ) );
	}

	/**
	 * Without a final answer the link stays as the deadline left it, and a later signal asks again.
	 *
	 * @return void
	 */
	public function test_a_link_still_unreported_stays_failed(): void {
		$link = $this->expired();

		$this->results_arrive();

		$this->assertSame( [ [ 'by_articles', [ 'NB-1' ] ] ], $this->lifecycle->reads );
		$this->assertSame( 'task_expired', $this->error_of( $link ) );
		$this->assertSame( [], $this->scheduler->of( self::POLL ) );

		$this->results_arrive();
		$this->assertCount( 2, $this->lifecycle->reads );
	}

	/**
	 * The poll that finds the deadline passed reads the result that is already there.
	 *
	 * @return void
	 */
	public function test_the_poll_that_expires_a_task_reads_what_is_already_there(): void {
		$link = $this->sent();

		$this->lifecycle->import = [ 'NB-1' => $this->imported() ];
		$this->lifecycle->cards  = [ 'c-1' => $this->card( Link_Record::STATE_CREATED, true, false ) ];
		$this->now              += Poll_Task_Runner::TASK_DEADLINE + 1;
		$this->results_arrive();

		$this->assertSame( Link_Record::STATE_CREATED, $this->state_of( $link ) );
	}

	/**
	 * A task still open is polled as before: no link is failed, and what is not reported stays submitted.
	 *
	 * @return void
	 */
	public function test_a_task_still_open_is_unchanged(): void {
		$link = $this->sent();

		$this->results_arrive();

		$this->assertSame( [ [ 'by_articles', [ 'NB-1' ] ] ], $this->lifecycle->reads );
		$this->assertSame( Link_Record::STATE_SUBMITTED, $this->state_of( $link ) );
		$this->assertSame( Async_Task::STATUS_POLLING, $this->ledger()->get( $this->task_id )->status() );
	}

	/**
	 * A card created after the card deadline is marked created.
	 *
	 * @return void
	 */
	public function test_a_card_created_after_its_deadline_is_marked_created(): void {
		$link = $this->card_overdue();

		$this->lifecycle->cards = [ 'c-1' => $this->card( Link_Record::STATE_CREATED, true, false ) ];
		$this->results_arrive();

		$this->assertSame( [ [ 'cards', [ 'c-1' ] ] ], $this->lifecycle->reads );
		$this->assertSame( Link_Record::STATE_CREATED, $this->state_of( $link ) );
		$this->assertSame( [ (int) $link->link_id() ], $this->seeded );
	}

	/**
	 * A card declined after the card deadline fails with the marketplace's words; one still on its way stays as it was.
	 *
	 * @return void
	 */
	public function test_only_a_final_card_moves_an_overdue_link(): void {
		$link = $this->card_overdue();

		$this->lifecycle->cards = [ 'c-1' => $this->card( Link_Record::STATE_PICS_DELIVERED, false, false ) ];
		$this->results_arrive();

		$this->assertSame( Link_Record::STATE_FAILED, $this->state_of( $link ) );
		$this->assertSame( 'card_not_created', $this->error_of( $link ) );

		$this->lifecycle->cards = [ 'c-1' => $this->card( Link_Record::STATE_FAILED, false, true ) ];
		$this->results_arrive();

		$this->assertSame( 'card_declined', $this->error_of( $link ) );
	}

	/**
	 * A failed late read is retried on the ladder and loses nothing.
	 *
	 * @return void
	 */
	public function test_a_failed_late_read_is_retried(): void {
		$link = $this->expired();

		$this->lifecycle->failure = Fake_Remote_Exception::of( Remote_Error::FAIL, 'HTTP 502' );
		$this->results_arrive();

		$this->assertSame( [ Backoff::seconds_after( 1 ) ], array_column( $this->scheduler->of( self::POLL ), 'delay' ) );
		$this->assertSame( 'task_expired', $this->error_of( $link ) );
	}

	/**
	 * A signal soon after a late read waits for the end of the quiet time, and a poll that runs early asks nothing.
	 *
	 * @return void
	 */
	public function test_a_task_asked_lately_is_left_alone(): void {
		$this->expired();
		$this->now += 100;

		$this->signal();
		$this->assertSame( [ Late_Reads::QUIET - 100 ], $this->delays() );

		$this->run_due_poll();

		$this->assertSame( [], $this->lifecycle->reads );
		$this->assertSame( [ Late_Reads::QUIET - 100 ], $this->delays() );
	}

	/**
	 * The fifth failed late read in a row ends them: later signals queue nothing and ask nothing.
	 *
	 * @return void
	 */
	public function test_the_fifth_failed_late_read_stops_for_good(): void {
		$link = $this->expired();
		$this->now += Late_Reads::QUIET;

		for ( $attempt = 1; $attempt <= Poll_Task_Runner::MAX_ATTEMPTS; $attempt++ ) {
			$this->lifecycle->failure = Fake_Remote_Exception::of( Remote_Error::FAIL, 'HTTP 502' );
			$this->signal();
			$this->run_due_poll();
			$this->now += Backoff::seconds_after( $attempt );
		}

		$this->assertSame( [], $this->delays(), 'no sixth try' );
		$this->assertCount( Poll_Task_Runner::MAX_ATTEMPTS, $this->lifecycle->reads );

		$this->now += 10 * Late_Reads::QUIET;
		$this->signal();
		$this->assertSame( [], $this->delays() );

		$this->poll_runner()->run( $this->task_id, 0 );
		$this->assertCount( Poll_Task_Runner::MAX_ATTEMPTS, $this->lifecycle->reads );
		$this->assertSame( 'task_expired', $this->error_of( $link ) );
		$this->assertSame( Async_Task::STATUS_EXPIRED, $this->ledger()->get( $this->task_id )->status() );
	}

	/**
	 * A throttle is a wait, not one of the five failures.
	 *
	 * @return void
	 */
	public function test_a_throttled_late_read_waits_and_does_not_count(): void {
		$this->expired();
		$this->now += Late_Reads::QUIET;

		for ( $round = 0; $round <= Poll_Task_Runner::MAX_ATTEMPTS; $round++ ) {
			$this->lifecycle->failure = Fake_Remote_Exception::of( Remote_Error::THROTTLE, 'slow down', 600 );
			$this->signal();
			$this->run_due_poll();
			$this->assertSame( [ 600 ], $this->delays() );
			$this->now += 600;
		}
	}

	/**
	 * One signal takes a bounded share of the tasks, and the next one the tasks that were left: none is shut out.
	 *
	 * @return void
	 */
	public function test_every_task_gets_its_turn(): void {
		$tasks = [];

		for ( $number = 1; $number <= Poll_Task_Runner::LATE_WAKE_LIMIT + 2; $number++ ) {
			$this->expired( 'NB-' . $number );
			$tasks[] = $this->task_id;
		}

		$this->now += Late_Reads::QUIET;
		$this->signal();
		$first = $this->woken();

		$this->now += 1;
		$this->signal();
		$second = $this->woken();

		$this->assertCount( Poll_Task_Runner::LATE_WAKE_LIMIT, $first );
		$this->assertCount( Poll_Task_Runner::LATE_WAKE_LIMIT, $second );
		$this->assertSame( [], array_diff( $tasks, $first, $second ) );
	}

	/**
	 * The tasks the waiting polls are for.
	 *
	 * @return int[]
	 */
	private function woken(): array {
		return array_map(
			static function ( array $action ): int {
				return (int) $action['args'][0];
			},
			$this->scheduler->of( self::POLL )
		);
	}

	/**
	 * A link reset after its task expired is not the task's any more: nothing is asked about it.
	 *
	 * @return void
	 */
	public function test_a_reset_link_is_not_revived(): void {
		$link = $this->expired();
		$this->service()->reset_links( $this->account_now(), [ (int) $link->link_id() ] );

		$this->poll_runner()->wake( $this->account_id );

		$this->assertSame( [], $this->scheduler->of( self::POLL ) );
	}

	/**
	 * A marketplace with task numbers reads its late result by the number.
	 *
	 * @return void
	 */
	public function test_a_task_number_marketplace_reads_late_results_by_the_number(): void {
		$this->lifecycle            = new Scripted_Scheduled_Lifecycle();
		$this->gateway->task_number = 'task-9001';
		$link                       = $this->expired();

		$this->lifecycle->import = [ 'NB-1' => $this->imported() ];
		$this->lifecycle->cards  = [ 'c-1' => $this->card( Link_Record::STATE_CREATED, true, false ) ];
		$this->results_arrive();

		$this->assertSame( [ 'import', 'task-9001' ], $this->lifecycle->reads[0] );
		$this->assertSame( Link_Record::STATE_CREATED, $this->state_of( $link ) );
	}

	/**
	 * Without its own cadence a marketplace asks nothing after a deadline, as before.
	 *
	 * @return void
	 */
	public function test_a_marketplace_without_a_cadence_asks_nothing_after_a_deadline(): void {
		$this->lifecycle = new Scripted_Article_Lifecycle();
		$link            = $this->expired();

		$this->lifecycle->import = [ 'NB-1' => $this->imported() ];
		$this->poll_runner()->run( $this->task_id, 0 );

		$this->assertSame( [], $this->lifecycle->reads );
		$this->assertSame( 'task_expired', $this->error_of( $link ) );
	}

	/**
	 * Sends a link, so it is `submitted` and owns a task.
	 *
	 * @param string $sku Article.
	 * @return Link_Record
	 */
	private function sent( string $sku = 'NB-1' ): Link_Record {
		$product = $this->add_product( [ 'sku' => $sku ] );
		$this->service()->enqueue( $this->account_now(), [ $product->get_id() ] );
		$link_id = (int) $this->link_of( (int) $product->get_id() )->link_id();

		$this->scheduler->actions = [];
		$this->export_runner()->run( $this->account_id, [ $link_id ], 0 );

		$link                     = $this->links()->get( $link_id );
		$this->task_id            = (int) $this->task_of( $link );
		$this->scheduler->actions = [];

		return $link;
	}

	/**
	 * Sends a link and lets its task expire without a result.
	 *
	 * @param string $sku Article.
	 * @return Link_Record
	 */
	private function expired( string $sku = 'NB-1' ): Link_Record {
		$link = $this->sent( $sku );

		$this->now += Poll_Task_Runner::TASK_DEADLINE + 1;
		$this->poll_runner()->run( $this->task_id, 0 );
		$this->forget();

		return $link;
	}

	/**
	 * Sends a link whose item is imported and whose card misses its deadline.
	 *
	 * @return Link_Record
	 */
	private function card_overdue(): Link_Record {
		$link = $this->sent();

		$this->lifecycle->import = [ 'NB-1' => $this->imported() ];
		$this->now              += Poll_Task_Runner::CARD_DEADLINE + 1;
		$this->poll_runner()->run( $this->task_id, 0 );
		$this->forget();

		$this->assertSame( 'card_not_created', $this->error_of( $link ) );

		return $link;
	}

	/**
	 * Forgets the reads and the queued actions so far.
	 *
	 * @return void
	 */
	private function forget(): void {
		$this->lifecycle->reads   = [];
		$this->scheduler->actions = [];
	}

	/**
	 * Signals new results and runs the poll the signal queued.
	 *
	 * @return void
	 */
	private function results_arrive(): void {
		$this->now += Late_Reads::QUIET;

		$this->signal();
		$this->assertSame( [ 0 ], $this->delays(), 'the task is woken' );

		$this->run_due_poll();
	}

	/**
	 * Signals new results with an empty queue.
	 *
	 * @return void
	 */
	private function signal(): void {
		$this->scheduler->actions = [];
		$this->poll_runner()->wake( $this->account_id );
	}

	/**
	 * Runs the waiting poll as the queue would.
	 *
	 * @return void
	 */
	private function run_due_poll(): void {
		$this->scheduler->start_running( self::POLL );
		$this->poll_runner()->run( $this->task_id, 0 );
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
	 * The delays of the waiting polls.
	 *
	 * @return int[]
	 */
	private function delays(): array {
		return array_column( $this->scheduler->of( self::POLL ), 'delay' );
	}

	/**
	 * An imported item with its card.
	 *
	 * @return Import_Outcome
	 */
	private function imported(): Import_Outcome {
		return new Import_Outcome( true, Link_Record::STATE_OFFER_VALIDATED, Task_Ledger::ITEM_IMPORTED, '', '', [], [ 'card_ref' => 'c-1' ] );
	}

	/**
	 * What the marketplace reports for the card.
	 *
	 * @param string $state   Card state.
	 * @param bool   $created The card exists.
	 * @param bool   $failed  The card is declined.
	 * @return Card_Outcome
	 */
	private function card( string $state, bool $created, bool $failed ): Card_Outcome {
		return new Card_Outcome(
			$state,
			$created,
			$failed,
			$state,
			[
				'card_ref'  => 'c-1',
				'model_ref' => 'm-1',
			]
		);
	}

	/**
	 * The state a link has now.
	 *
	 * @param Link_Record $link Link.
	 * @return string
	 */
	private function state_of( Link_Record $link ): string {
		return $this->links()->get( (int) $link->link_id() )->card_state();
	}

	/**
	 * The error code a link has now.
	 *
	 * @param Link_Record $link Link.
	 * @return string
	 */
	private function error_of( Link_Record $link ): string {
		return $this->links()->last_error( (int) $link->link_id() )['code'];
	}
}
