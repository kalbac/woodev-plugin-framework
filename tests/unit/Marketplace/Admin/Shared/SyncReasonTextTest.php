<?php
/**
 * Unit tests for D7 Sync_Reason_Text mapper.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Admin\Shared;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Admin\Shared\Sync_Reason_Text;
use Woodev\Framework\Marketplace\Diagnostics\Sync_Reason;
use Woodev\Framework\Marketplace\Diagnostics\Why_Not_Syncing;
use Woodev\Framework\Marketplace\Links\Product_Link;
use Woodev\Tests\Unit\TestCase;

final class SyncReasonTextTest extends TestCase {

	public function test_maps_every_d7_sync_reason_code_to_russian_sentence(): void {
		$cases = [
			[
				new Sync_Reason( Sync_Reason::LICENSE_INVALID ),
				'Лицензия не действует',
			],
			[
				new Sync_Reason( Sync_Reason::ACCOUNT_DISABLED ),
				'Аккаунт выключен',
			],
			[
				new Sync_Reason( Sync_Reason::KEY_ROLE_MISSING ),
				'нет нужных прав',
			],
			[
				new Sync_Reason( Sync_Reason::KEY_INVALID ),
				'Ключ недействителен или истёк',
			],
			[
				new Sync_Reason( Sync_Reason::NOT_LINKED ),
				'не связан с карточкой маркетплейса',
			],
			[
				new Sync_Reason( Sync_Reason::CARD_PENDING, [ 'state' => 'moderating' ] ),
				'moderating',
			],
			[
				new Sync_Reason( Sync_Reason::STOCK_SYNC_OFF ),
				'Синхронизация остатков выключена',
			],
			[
				new Sync_Reason( Sync_Reason::NO_WAREHOUSE ),
				'Не выбран склад',
			],
			[
				new Sync_Reason( Sync_Reason::RATE_LIMITED, [ 'seconds' => 42 ] ),
				'42 с.',
			],
			[
				new Sync_Reason( Sync_Reason::RETRY_SCHEDULED, [ 'seconds' => 17 ] ),
				'17 с.',
			],
			[
				new Sync_Reason( Sync_Reason::LAST_ERROR, [ 'message' => 'SKU mismatch' ] ),
				'SKU mismatch',
			],
		];

		foreach ( $cases as list( $reason, $needle ) ) {
			$sentence = Sync_Reason_Text::sentence( $reason );
			$this->assertStringContainsString( $needle, $sentence );
			$this->assertStringNotContainsStringIgnoringCase( 'ozon', $sentence );
		}
	}

	/**
	 * A price that did not take effect has a reason of its own, in the place of «the last error»: a refusal quotes the marketplace, a
	 * quarantine and an expiry are shown as stored.
	 *
	 * @return void
	 */
	public function test_a_price_that_did_not_take_effect_has_its_own_reason(): void {
		$link    = new Product_Link( 1, 10, 0, 'SKU-10', [], Product_Link::STATE_CREATED, [ 'sync_stock' => true ] );
		$account = new Account( 1, 'fake', 'Shop', true );
		$facts   = [ 'default_warehouse_id' => 5 ];
		$cases   = [
			Sync_Reason::PRICE_REFUSED     => [ 'Too low', 'Маркетплейс не принял новую цену: Too low' ],
			Sync_Reason::PRICE_QUARANTINED => [ 'Площадка держит новую цену в карантине: она намного ниже текущей', 'Площадка держит новую цену в карантине: она намного ниже текущей' ],
			Sync_Reason::PRICE_EXPIRED     => [ 'Маркетплейс не сообщил, принял ли он новую цену. Она будет отправлена ещё раз.', 'Маркетплейс не сообщил, принял ли он новую цену. Она будет отправлена ещё раз.' ],
		];

		foreach ( $cases as $code => list( $stored, $sentence ) ) {
			$reasons = Why_Not_Syncing::reasons(
				$link,
				$account,
				$facts + [
					'price_error_code' => $code,
					'price_error'      => $stored,
				]
			);

			$this->assertSame( [ $code ], [ $reasons[0]->code() ] );
			$this->assertSame( [ $sentence ], Sync_Reason_Text::sentences( $reasons ) );
		}
	}

	public function test_a_postponed_send_is_not_blamed_on_a_rate_limit(): void {
		$link    = new Product_Link( 1, 10, 0, 'SKU-10', [], Product_Link::STATE_CREATED, [ 'sync_stock' => true ] );
		$account = new Account( 1, 'fake', 'Shop', true );
		$reasons = Why_Not_Syncing::reasons(
			$link,
			$account,
			[
				'default_warehouse_id' => 5,
				'retry_after_seconds'  => 31,
			]
		);

		$this->assertSame( [ 'Отправка отложена — следующая попытка через 31 с.' ], Sync_Reason_Text::sentences( $reasons ) );
	}

	public function test_falls_back_to_code_for_unknown_future_reason(): void {
		$reason = new Sync_Reason( 'future_custom_reason' );

		$this->assertSame( 'future_custom_reason', Sync_Reason_Text::sentence( $reason ) );
	}

	public function test_sentences_maps_why_not_syncing_output_in_priority_order(): void {
		$link    = new Product_Link( 1, 10, 0, 'SKU-10', [], Product_Link::STATE_UNLINKED, [ 'sync_stock' => false ] );
		$account = new Account( 1, 'fake', 'Shop', false, [ 'cabinet' => '1', 'token' => 't' ] );
		$reasons = Why_Not_Syncing::reasons(
			$link,
			$account,
			[
				'license_ok'           => false,
				'default_warehouse_id' => null,
			]
		);

		$sentences = Sync_Reason_Text::sentences( $reasons );

		$this->assertCount( count( $reasons ), $sentences );
		$this->assertStringContainsString( 'Лицензия не действует', $sentences[0] );
		$this->assertStringContainsString( 'Аккаунт выключен', $sentences[1] );
	}
}
