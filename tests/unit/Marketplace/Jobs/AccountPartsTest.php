<?php
/**
 * The parts of an account's access (#2102).
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Jobs;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;
use Woodev\Framework\Admin\Records\Activity_Normalizer;
use Woodev\Framework\Admin\Records\Records_Definition;
use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Account\Account_Part;
use Woodev\Framework\Marketplace\Account\Account_Parts;
use Woodev\Framework\Marketplace\Account\Part_Request;
use Woodev\Framework\Marketplace\Account\Credential_Fields;
use Woodev\Framework\Marketplace\Account\Part_State;
use Woodev\Framework\Marketplace\Admin\Pages\Products\Product_Action_Parts;
use Woodev\Framework\Marketplace\Admin\Pages\Products\Remote_Cards_Definition;
use Woodev\Framework\Marketplace\Admin\Pages\Tools\Check_Access_Tool;
use Woodev\Framework\Marketplace\Admin\Pages\Tools\Tool_Registry;
use Woodev\Framework\Marketplace\Admin\Pages\Tools\Tool_Runner;
use Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Bulk;
use Woodev\Framework\Marketplace\Admin\Shared\Label_Availability;
use Woodev\Framework\Marketplace\Admin\Shared\Part_Text;
use Woodev\Framework\Marketplace\Admin\Shared\Posting_Action_Gate;
use Woodev\Framework\Marketplace\Admin\Shared\Sync_Reason_Text;
use Woodev\Framework\Marketplace\Capabilities\Marketplace_Adapter;
use Woodev\Framework\Marketplace\Diagnostics\Api_Error_Ring;
use Woodev\Framework\Marketplace\Diagnostics\Sync_Reason;
use Woodev\Framework\Marketplace\Diagnostics\Why_Not_Syncing;
use Woodev\Framework\Marketplace\Jobs\Account_Job;
use Woodev\Framework\Marketplace\Jobs\Check_Parts_Runner;
use Woodev\Framework\Marketplace\Jobs\Job_Gate;
use Woodev\Framework\Marketplace\Jobs\Part_Check;
use Woodev\Framework\Marketplace\Jobs\Remote_Error;
use Woodev\Framework\Marketplace\Links\Product_Link;
use Woodev\Framework\Marketplace\Settings\Accounts_Sections;
use Woodev\Tests\Unit\Marketplace\Data\Support\Sqlite_Tables;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Fake_Remote_Exception;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Fake_Settings_Descriptor;
use Woodev\Tests\Unit\Marketplace\Support\Sync_Test_Case;

/**
 * How the states are stored, what a closed part holds back and what the merchant reads about it.
 */
final class AccountPartsTest extends Sync_Test_Case {
	private const REFUSAL  = 'Subscription is required for this method.';
	private const NOTE     = 'Обычно нужна платная подписка';
	private const NEEDS    = 'Нужен тариф с остатками';

	/**
	 * Stores part states for the test's account.
	 *
	 * @param Part_State[] $states States.
	 * @return void
	 */
	private function learn( array $states ): void {
		$this->assertTrue( $this->accounts()->set_part_states_for_credentials( $this->account_id, $this->account_now()->credentials(), $states ) );
	}

	/**
	 * An adapter that answers about parts with the given states.
	 *
	 * @param Part_State[] $states States.
	 * @return Marketplace_Adapter
	 */
	private function adapter_with_parts( array $states ): Marketplace_Adapter {
		$adapter = Mockery::mock( Marketplace_Adapter::class, Account_Parts::class );
		$adapter->shouldReceive( 'credential_fields' )->andReturn( new Credential_Fields( 'cabinet_ref', [ 'api_token' ] ) );
		$adapter->shouldReceive( 'check_parts' )->andReturn( $states );

		return $adapter;
	}

	/**
	 * An adapter whose answer about parts is made by a callback.
	 *
	 * @param callable $answer `function ( Account, Part_Request ): Part_State[]`.
	 * @return Marketplace_Adapter
	 */
	private function adapter_answering( callable $answer ): Marketplace_Adapter {
		$adapter = Mockery::mock( Marketplace_Adapter::class, Account_Parts::class );
		$adapter->shouldReceive( 'credential_fields' )->andReturn( new Credential_Fields( 'cabinet_ref', [ 'api_token' ] ) );
		$adapter->shouldReceive( 'error_classifier' )->andReturn( $this->classifier );
		$adapter->shouldReceive( 'settings_descriptor' )->andReturn( new Fake_Settings_Descriptor( new Credential_Fields( 'cabinet_ref', [ 'api_token' ] ) ) );
		$adapter->shouldReceive( 'check_parts' )->andReturnUsing( $answer );

		return $adapter;
	}

	/**
	 * The daily job over the test database.
	 *
	 * @param Marketplace_Adapter $adapter Adapter.
	 * @return Check_Parts_Runner
	 */
	private function runner( Marketplace_Adapter $adapter ): Check_Parts_Runner {
		$ring = new Api_Error_Ring( $this->db, Sqlite_Tables::table( 'api_errors' ), $this->clock() );
		$job  = Check_Parts_Runner::job( $this->job_gate(), $this->classifier, $ring, [ $this, 'log_line' ] );

		return new Check_Parts_Runner( $this->names(), $job, $this->accounts(), Sqlite_Tables::MARKETPLACE_ID, new Part_Check( $this->accounts(), $adapter, $this->clock() ), [ $this, 'log_line' ] );
	}

	/**
	 * The questions the daily job scheduled again, as `[ delay, attempt, put-offs ]`.
	 *
	 * @return array<int,int[]>
	 */
	private function retries_scheduled(): array {
		return array_values(
			array_map(
				static function ( array $action ): array {
					return [ $action['delay'], $action['args'][1], $action['args'][2] ];
				},
				$this->scheduler->actions
			)
		);
	}

	public function test_a_passing_failure_of_the_daily_job_is_tried_again_on_the_ladder_and_then_given_up(): void {
		$adapter = $this->adapter_answering(
			static function (): array {
				throw Fake_Remote_Exception::of( Remote_Error::RETRY, 'server unavailable' );
			}
		);

		$this->runner( $adapter )->run( $this->account_id );

		$this->assertSame( [ [ 60, 1, 0 ] ], $this->retries_scheduled() );

		$this->scheduler->actions = [];
		$this->now               += DAY_IN_SECONDS;
		$this->runner( $adapter )->run( $this->account_id, Account_Job::MAX_ATTEMPTS - 1, 0 );

		$this->assertSame( [], $this->retries_scheduled() );
	}

	public function test_a_throttle_holds_back_the_tool_and_the_job_until_the_named_wait_is_over(): void {
		$calls   = 0;
		$adapter = $this->adapter_answering(
			static function () use ( &$calls ): array {
				++$calls;
				throw Fake_Remote_Exception::of( Remote_Error::THROTTLE, 'wait', 600 );
			}
		);
		$tool    = Check_Access_Tool::create( $this->accounts(), $adapter );
		$runner  = new Tool_Runner(
			new Tool_Registry( [ $tool ] ),
			static function () {
				return null;
			},
			static function () {},
			static function () {
				return true;
			},
			[ $this, 'log_line' ]
		);
		$runner->run( Check_Access_Tool::ID, $this->account_id );
		$second = $runner->run( Check_Access_Tool::ID, $this->account_id );

		$this->assertSame( 1, $calls );
		$this->assertFalse( $second->is_success() );
		$this->assertStringContainsString( 'мин.', $second->get_message() );
	}

	public function test_the_daily_job_waits_out_a_hold_another_question_left(): void {
		$this->accounts()->set_part_hold_for_credentials( $this->account_id, $this->account_now()->credentials(), 0, self::NOW + 600 );
		$calls   = 0;
		$adapter = $this->adapter_answering(
			static function () use ( &$calls ): array {
				++$calls;
				return [];
			}
		);

		$this->runner( $adapter )->run( $this->account_id );

		$this->assertSame( 0, $calls );
		$this->assertSame( [ [ 600, 0, 1 ] ], $this->retries_scheduled() );
	}

	/**
	 * Stands in for the WordPress HTTP API under the framework's guard: it runs the two filters as `WP_Http::request()` does and
	 * keeps what was really sent.
	 *
	 * @param array<int,array<string,mixed>> $sent    Arguments of the sent requests.
	 * @param array<string,callable>         $filters Filters in place, by hook.
	 * @return callable `function (): mixed`, one request with a 60 second timeout.
	 */
	private function http_api( array &$sent, array &$filters ): callable {
		foreach ( [ 'http_request_args', 'pre_http_request' ] as $hook ) {
			Filters\expectAdded( $hook )->once()->whenHappen(
				static function ( callable $filter ) use ( $hook, &$filters ): void {
					$filters[ $hook ] = $filter;
				}
			);
			Filters\expectRemoved( $hook )->once()->whenHappen(
				static function () use ( $hook, &$filters ): void {
					unset( $filters[ $hook ] );
				}
			);
		}

		return static function () use ( &$sent, &$filters ) {
			$args     = $filters['http_request_args']( [ 'timeout' => 60 ] );
			$response = $filters['pre_http_request']( false, $args );

			if ( false === $response ) {
				$sent[] = $args;
			}

			return $response;
		};
	}

	public function test_the_framework_holds_a_question_to_its_requests_at_the_http_api(): void {
		$sent    = [];
		$filters = [];
		$send    = $this->http_api( $sent, $filters );
		$last    = null;
		$check   = new Part_Check(
			$this->accounts(),
			$this->adapter_answering(
				static function () use ( $send, &$last ): array {
					for ( $call = 0; $call <= Part_Request::MAX_CALLS; ++$call ) {
						$last = $send();
					}
					return [];
				}
			),
			$this->clock()
		);

		$check->run( $this->account_now() );

		$this->assertCount( Part_Request::MAX_CALLS, $sent );
		$this->assertInstanceOf( \WP_Error::class, $last );
		$this->assertSame( (float) Part_Request::SECONDS, (float) $sent[0]['timeout'] );
		$this->assertSame( 0, $sent[0]['redirection'] );
		$this->assertSame( [], $filters, 'the guard is gone after the question' );
		$this->assertSame( 60, $check->seconds_left( $this->account_now() ) );
	}

	public function test_no_request_starts_after_the_deadline_and_the_guard_leaves_with_an_exception(): void {
		$sent    = [];
		$filters = [];
		$send    = $this->http_api( $sent, $filters );
		$check   = new Part_Check(
			$this->accounts(),
			$this->adapter_answering(
				function () use ( $send ): array {
					$this->now += Part_Request::SECONDS - 5;
					$send();
					$this->now += 5;
					$send();
					throw new \RuntimeException( 'the client gave up' );
				}
			),
			$this->clock()
		);

		$this->assertSame( [], $check->run( $this->account_now() ) );
		$this->assertCount( 1, $sent );
		$this->assertSame( 5.0, (float) $sent[0]['timeout'] );
		$this->assertSame( [], $filters );
		$this->assertSame( 60, $check->seconds_left( $this->account_now() ) );
	}

	public function test_a_long_requirement_of_an_unknown_part_does_not_break_the_records_response(): void {
		Functions\when( 'wp_strip_all_tags' )->returnArg();
		$this->learn( [ Part_State::unknown( Account_Part::PRICES, str_repeat( 'Requirement sentence. ', 30 ) ) ] );
		$definition = Records_Definition::from_array( Remote_Cards_Definition::build( [], 'Fake' ) );

		$line = Activity_Normalizer::account(
			$definition,
			Product_Action_Parts::account_line( $this->account_now(), Activity_Normalizer::idle_account(), [ Remote_Cards_Definition::REFRESH ] )
		);

		$this->assertLessThanOrEqual( Part_Text::MAX_LENGTH, mb_strlen( $line['blocked_reasons'][ Remote_Cards_Definition::REFRESH ] ) );
		$this->assertStringContainsString( '…', $line['blocked_reasons'][ Remote_Cards_Definition::REFRESH ] );
	}

	public function test_a_part_left_unread_keeps_the_others_and_is_asked_again(): void {
		$adapter = $this->adapter_answering(
			static function ( Account $account, Part_Request $request ): array {
				$request->retry_later();
				return [ Part_State::refused( Account_Part::ORDERS, self::REFUSAL ) ];
			}
		);

		$this->runner( $adapter )->run( $this->account_id );

		$this->assertFalse( $this->account_now()->allows_part( Account_Part::ORDERS ) );
		$this->assertSame( [ [ 60, 1, 0 ] ], $this->retries_scheduled() );
	}

	public function test_a_recheck_that_reads_nothing_keeps_the_stored_refusal_of_the_tested_keys_only(): void {
		$this->learn( [ Part_State::refused( Account_Part::PUBLICATION, self::REFUSAL, self::NOTE ) ] );
		$adapter  = $this->adapter_with_parts( [] );
		$accounts = $this->accounts();
		$recheck  = \Closure::bind(
			function ( Account $probe ) use ( $accounts, $adapter ): Account {
				$this->store   = $accounts;
				$this->adapter = $adapter;

				return $this->check_parts( $probe );
			},
			( new \ReflectionClass( Accounts_Sections::class ) )->newInstanceWithoutConstructor(),
			Accounts_Sections::class
		);

		$same  = $recheck( new Account( $this->account_id, Sqlite_Tables::MARKETPLACE_ID, 'Shop', true, $this->account_now()->credentials() ) );
		$other = $recheck(
			new Account(
				$this->account_id,
				Sqlite_Tables::MARKETPLACE_ID,
				'Shop',
				true,
				[
					'cabinet_ref' => 'cabinet-4417',
					'api_token'   => 'tok-new-2222',
				]
			)
		);

		$this->assertFalse( $same->allows_part( Account_Part::PUBLICATION ) );
		$this->assertSame( [], $other->part_states() );
	}

	public function test_each_blocked_action_carries_its_own_whole_reason(): void {
		$this->learn(
			[
				Part_State::refused( Account_Part::PRICES, str_repeat( 'Marketplace sentence. ', 40 ), 'PRICE_NOTE' ),
				Part_State::refused( Account_Part::PUBLICATION, 'Publication refused', 'PUBLICATION_NOTE' ),
			]
		);

		$line = Product_Action_Parts::account_line( $this->account_now(), Activity_Normalizer::idle_account(), [ Remote_Cards_Definition::REFRESH, Remote_Cards_Definition::IMPORT ] );

		$this->assertStringContainsString( 'PRICE_NOTE', $line['blocked_reasons'][ Remote_Cards_Definition::REFRESH ] );
		$this->assertStringContainsString( 'PUBLICATION_NOTE', $line['blocked_reasons'][ Remote_Cards_Definition::IMPORT ] );
		$this->assertStringNotContainsString( 'PRICE_NOTE', $line['blocked_reasons'][ Remote_Cards_Definition::IMPORT ] );
		$this->assertLessThanOrEqual( Part_Text::MAX_LENGTH, mb_strlen( $line['blocked_reasons'][ Remote_Cards_Definition::REFRESH ] ) );
		$this->assertStringContainsString( Part_Text::label( Account_Part::PUBLICATION ), $line['text'] );
		$this->assertLessThanOrEqual( Part_Text::MAX_LENGTH, mb_strlen( $line['text'] ) );
	}

	public function test_a_part_never_asked_about_is_open_and_a_refused_one_is_not(): void {
		$this->assertTrue( $this->account_now()->allows_part( Account_Part::PRICES ) );

		$this->learn( [ Part_State::refused( Account_Part::PRICES, self::REFUSAL ), Part_State::available( Account_Part::ORDERS ) ] );

		$this->assertFalse( $this->account_now()->allows_part( Account_Part::PRICES ) );
		$this->assertTrue( $this->account_now()->allows_part( Account_Part::ORDERS ) );
		$this->assertTrue( $this->account_now()->allows_part( Account_Part::STOCK ) );
	}

	public function test_an_unknown_part_opens_only_with_the_merchants_switch(): void {
		$this->learn( [ Part_State::unknown( Account_Part::STOCK, self::NEEDS ) ] );

		$this->assertFalse( $this->account_now()->allows_part( Account_Part::STOCK ) );

		$this->set_account( [ Account_Part::switch_key( Account_Part::STOCK ) => true ] );

		$this->assertTrue( $this->account_now()->allows_part( Account_Part::STOCK ) );
	}

	public function test_a_part_that_turns_available_replaces_the_refusal(): void {
		$this->learn( [ Part_State::refused( Account_Part::PRICES, self::REFUSAL ) ] );
		$this->learn( [ Part_State::available( Account_Part::PRICES ) ] );

		$this->assertTrue( $this->account_now()->allows_part( Account_Part::PRICES ) );
	}

	public function test_new_credentials_forget_the_states_and_old_ones_cannot_write_them(): void {
		$old = $this->account_now()->credentials();
		$this->learn( [ Part_State::refused( Account_Part::PRICES, self::REFUSAL ) ] );

		$account = $this->account_now();
		$this->accounts()->save(
			new Account(
				$account->id(),
				Sqlite_Tables::MARKETPLACE_ID,
				$account->name(),
				true,
				[
					'cabinet_ref' => 'cabinet-4417',
					'api_token'   => 'tok-new-2222',
				],
				null,
				$account->settings()
			)
		);

		$this->assertSame( [], $this->account_now()->part_states() );
		$this->assertFalse( $this->accounts()->set_part_states_for_credentials( $this->account_id, $old, [ Part_State::available( Account_Part::PRICES ) ] ) );
	}

	public function test_the_gate_holds_back_only_the_jobs_of_a_closed_part(): void {
		$this->learn( [ Part_State::refused( Account_Part::PRICES, self::REFUSAL ) ] );

		$this->assertSame( Job_Gate::PART_DELAY, $this->job_gate()->check( $this->account_id, Account_Part::PRICES )[1] );
		$this->assertSame( 0, $this->job_gate()->check( $this->account_id, Account_Part::ORDERS )[1] );
		$this->assertSame( 0, $this->job_gate()->check( $this->account_id )[1] );
	}

	public function test_the_check_stores_the_answers_with_the_time_and_without_secrets(): void {
		$adapter = $this->adapter_with_parts( [ Part_State::refused( Account_Part::PRICES, 'No access for tok-0000-1111', self::NOTE ) ] );

		( new Part_Check( $this->accounts(), $adapter, $this->clock() ) )->run( $this->account_now() );

		$state = $this->account_now()->part_state( Account_Part::PRICES );
		$this->assertSame( Part_State::REFUSED, $state->state() );
		$this->assertSame( self::NOW, $state->checked_at()->getTimestamp() );
		$this->assertStringNotContainsString( 'tok-0000-1111', $state->marketplace_message() );
	}

	public function test_an_adapter_without_the_interface_is_left_as_it_was(): void {
		$adapter = Mockery::mock( Marketplace_Adapter::class );

		$this->assertSame( [], ( new Part_Check( $this->accounts(), $adapter, $this->clock() ) )->run( $this->account_now() ) );
		$this->assertSame( [], $this->account_now()->part_states() );
		$this->assertTrue( $this->account_now()->allows_part( Account_Part::PUBLICATION ) );
	}

	public function test_the_daily_job_asks_about_the_account(): void {
		$adapter = $this->adapter_with_parts( [ Part_State::refused( Account_Part::ORDERS, self::REFUSAL ) ] );

		$this->runner( $adapter )->run( $this->account_id );

		$this->assertFalse( $this->account_now()->allows_part( Account_Part::ORDERS ) );
	}

	public function test_a_refusal_reads_as_both_sentences_on_the_order_screens(): void {
		$this->learn( [ Part_State::refused( Account_Part::ORDERS, self::REFUSAL, self::NOTE ) ] );

		$sentence = ( new Posting_Action_Gate( new Label_Availability( null ) ) )->write_refusal( $this->account_now() );

		$this->assertStringContainsString( self::REFUSAL, $sentence );
		$this->assertStringContainsString( self::NOTE . '.', $sentence );
	}

	public function test_an_unknown_part_says_what_it_needs(): void {
		$this->learn( [ Part_State::unknown( Account_Part::STOCK, self::NEEDS ) ] );

		$this->assertStringContainsString( self::NEEDS, Part_Text::refusal( $this->account_now(), Account_Part::STOCK ) );
		$this->assertStringContainsString( self::NEEDS, Part_Text::summary( $this->account_now(), Account_Part::STOCK ) );
		$this->assertSame( '', Part_Text::marketplace_refusals( $this->account_now() ) );
	}

	public function test_the_product_table_blocks_the_actions_of_a_refused_part_and_says_why(): void {
		$this->learn( [ Part_State::refused( Account_Part::PRICES, self::REFUSAL, self::NOTE ) ] );
		$idle = [
			'active'          => false,
			'text'            => '',
			'blocked_actions' => [],
			'observed_at'     => '',
		];

		$line = Product_Action_Parts::account_line( $this->account_now(), $idle, [ Site_Products_Bulk::EXPORT, Site_Products_Bulk::SEND_PRICE, Site_Products_Bulk::PULL_PRICES ] );

		$this->assertSame( [ Site_Products_Bulk::SEND_PRICE, Site_Products_Bulk::PULL_PRICES ], $line['blocked_actions'] );
		$this->assertSame( Part_Text::refusal( $this->account_now(), Account_Part::PRICES ), $line['text'] );
		$this->assertSame( $idle, Product_Action_Parts::account_line( $this->account_now(), $idle, [ Site_Products_Bulk::EXPORT ] ) );
	}

	public function test_why_not_syncing_names_a_closed_part(): void {
		$this->learn( [ Part_State::refused( Account_Part::STOCK, self::REFUSAL, self::NOTE ) ] );
		$link = new Product_Link( $this->account_id, 101, 0, 'sku', [], Product_Link::STATE_CREATED, [ 'sync_stock' => true ], self::WAREHOUSE );

		$reasons = Why_Not_Syncing::reasons( $link, $this->account_now(), [] );

		$this->assertSame( [ Sync_Reason::PART_CLOSED ], array_map( static function ( Sync_Reason $reason ): string {
			return $reason->code();
		}, $reasons ) );
		$this->assertStringContainsString( self::REFUSAL, Sync_Reason_Text::sentence( $reasons[0] ) );
		$this->assertStringContainsString( self::NOTE, Sync_Reason_Text::sentence( $reasons[0] ) );
	}
}
