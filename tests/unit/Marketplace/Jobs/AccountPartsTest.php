<?php
/**
 * The parts of an account's access (#2102).
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Jobs;

use Mockery;
use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Account\Account_Part;
use Woodev\Framework\Marketplace\Account\Account_Parts;
use Woodev\Framework\Marketplace\Account\Credential_Fields;
use Woodev\Framework\Marketplace\Account\Part_State;
use Woodev\Framework\Marketplace\Admin\Pages\Products\Product_Action_Parts;
use Woodev\Framework\Marketplace\Admin\Pages\Products\Site_Products_Bulk;
use Woodev\Framework\Marketplace\Admin\Shared\Label_Availability;
use Woodev\Framework\Marketplace\Admin\Shared\Part_Text;
use Woodev\Framework\Marketplace\Admin\Shared\Posting_Action_Gate;
use Woodev\Framework\Marketplace\Admin\Shared\Sync_Reason_Text;
use Woodev\Framework\Marketplace\Capabilities\Marketplace_Adapter;
use Woodev\Framework\Marketplace\Diagnostics\Sync_Reason;
use Woodev\Framework\Marketplace\Diagnostics\Why_Not_Syncing;
use Woodev\Framework\Marketplace\Jobs\Check_Parts_Runner;
use Woodev\Framework\Marketplace\Jobs\Job_Gate;
use Woodev\Framework\Marketplace\Jobs\Part_Check;
use Woodev\Framework\Marketplace\Links\Product_Link;
use Woodev\Tests\Unit\Marketplace\Data\Support\Sqlite_Tables;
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
		$runner  = new Check_Parts_Runner( $this->names(), $this->job_gate(), $this->accounts(), Sqlite_Tables::MARKETPLACE_ID, new Part_Check( $this->accounts(), $adapter, $this->clock() ), $this->classifier, [ $this, 'log_line' ] );

		$runner->run( $this->account_id );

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
