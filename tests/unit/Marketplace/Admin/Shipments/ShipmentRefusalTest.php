<?php
/**
 * The status a shipment refusal answers: never a 5xx for a refusal with a reason (#2077).
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Admin\Shipments;

use Woodev\Framework\Admin\Records\Action_State_Exception;
use Woodev\Framework\Marketplace\Data\Wpdb_Shipment_Store;
use Woodev\Framework\Marketplace\Jobs\Remote_Error;
use Woodev\Framework\Marketplace\Shipments\Shipment_Refused;
use Woodev\Tests\Unit\Marketplace\Admin\Support\Fake_Shipment_Marketplace;
use Woodev\Tests\Unit\Marketplace\Support\Fake_Marketplace\Fake_Remote_Exception;

/**
 * A proxy or a bot filter in front of the shop may replace the body of a 5xx, so a refusal the marketplace answered with a
 * reason travels as a 422 and keeps its sentence; 502 is left for a lost answer and a request that never left the site.
 *
 * @covers \Woodev\Framework\Marketplace\Flows\Shipment_Service
 */
final class ShipmentRefusalTest extends Shipments_Test_Case {
	/**
	 * An adapter's refusal asking for a 5xx is passed on as a 422 with the same sentence, and its claim is freed.
	 *
	 * @return void
	 */
	public function test_an_adapter_refusal_never_answers_a_5xx(): void {
		foreach ( [ 500, 502, 503 ] as $status ) {
			$this->marketplace->failures['create_shipment'] = new Shipment_Refused( 'Маркетплейс отказал.', $status );

			$refusal = $this->refused_create();

			$this->assertSame( 422, $refusal->getCode(), (string) $status );
			$this->assertSame( 'Маркетплейс отказал.', $refusal->getMessage() );
		}

		$this->marketplace->failures = [];
		$this->shipment_service()->create( $this->account(), 'Понедельник' );

		$this->assertSame( 4, $this->calls( 'create_shipment' ), 'A refused creation is sent again at once.' );
	}

	/**
	 * A refusal below 500 keeps the status the adapter gave it; no status stays no status.
	 *
	 * @return void
	 */
	public function test_a_refusal_below_500_keeps_its_status(): void {
		foreach ( [ 403, 409, 429, 0 ] as $status ) {
			$this->marketplace->failures['create_shipment'] = new Shipment_Refused( 'Нельзя.', $status );

			$this->assertSame( $status, $this->refused_create()->getCode(), (string) $status );
		}
	}

	/**
	 * A technical failure the classifier knows as a sent refusal answers 422 with the marketplace's text, not the generic
	 * sentence, and its claim is held: the failed request may not have been the whole change.
	 *
	 * @return void
	 */
	public function test_a_classified_refusal_answers_422_with_the_marketplaces_text(): void {
		$this->marketplace->failures['create_shipment'] = Fake_Remote_Exception::of( Remote_Error::FAIL, 'Поставка уже передана.' );

		$refusal = $this->refused_create();

		$this->assertSame( 422, $refusal->getCode() );
		$this->assertSame( 'Поставка уже передана.', $refusal->getMessage() );

		$this->marketplace->failures = [];

		$this->assertStringContainsString( 'ответа не было', $this->refused_create()->getMessage() );
		$this->assertSame( 1, $this->calls( 'create_shipment' ), 'A classified refusal does not free the claim.' );
	}

	/**
	 * A creation the marketplace made before a follow-up request of the adapter was refused is not made a second time.
	 *
	 * @return void
	 */
	public function test_a_done_creation_is_not_sent_again_after_a_classified_failure(): void {
		foreach ( [ Remote_Error::FAIL, Remote_Error::API_CHANGED, Remote_Error::ARTICLE_TAKEN ] as $consequence ) {
			$this->marketplace->lost['create_shipment'] = Fake_Remote_Exception::of( $consequence, 'Повторное чтение отклонено.' );

			$this->assertSame( 422, $this->refused_create( $consequence )->getCode(), $consequence );

			$this->marketplace->lost = [];
			$repeat                  = $this->refused_create( $consequence );

			$this->assertSame( 409, $repeat->getCode(), $consequence );
			$this->assertStringContainsString( 'ответа не было', $repeat->getMessage(), $consequence );
		}

		$this->assertSame( 3, $this->calls( 'create_shipment' ) );
		$this->assertCount( 3, $this->marketplace->shipments, 'One shipment per creation, no duplicate.' );
	}

	/**
	 * Units the marketplace added before a later request of the adapter was refused are not sent a second time.
	 *
	 * @return void
	 */
	public function test_added_units_are_not_sent_again_after_a_classified_failure(): void {
		$key    = $this->shipment_service()->create( $this->account(), 'Понедельник' );
		$orders = [ $this->wc_orders[101], $this->wc_orders[102] ];

		$this->marketplace->lost['add_units'] = Fake_Remote_Exception::of( Remote_Error::FAIL, 'Вторая часть отклонена.' );

		try {
			$this->shipment_service()->add( $this->account(), $orders, $key );
			$this->fail( 'The addition must be refused.' );
		} catch ( Shipment_Refused $e ) {
			$this->assertSame( 422, $e->getCode() );
			$this->assertSame( 'Вторая часть отклонена.', $e->getMessage() );
		}

		$this->marketplace->lost = [];
		$repeat                  = $this->shipment_service()->add( $this->account(), $orders, $key );

		$this->assertCount( 2, $repeat->skipped(), 'Both units are held.' );
		$this->assertStringContainsString( 'ответа не было', $repeat->skipped()[0]['reason'] );
		$this->assertSame( 1, $this->calls( 'add_units' ) );
	}

	/**
	 * A sent refusal the marketplace gave no text for still tells the merchant something.
	 *
	 * @return void
	 */
	public function test_a_classified_refusal_without_a_text_gets_a_plain_sentence(): void {
		foreach ( [ '', "  \n" ] as $i => $text ) {
			$this->marketplace->failures['create_shipment'] = Fake_Remote_Exception::of( Remote_Error::FAIL, $text );

			$refusal = $this->refused_create( 'Пусто ' . $i );

			$this->assertSame( 422, $refusal->getCode() );
			$this->assertSame( 'Маркетплейс отказал и не назвал причину.', $refusal->getMessage() );
		}
	}

	/**
	 * A lost answer stays a 502 with the sentence that promises nothing, and the claim is held.
	 *
	 * @return void
	 */
	public function test_a_lost_answer_stays_a_502_and_holds_the_claim(): void {
		$this->marketplace->lost['create_shipment'] = Fake_Remote_Exception::of( Remote_Error::RETRY, 'timeout' );

		$refusal = $this->refused_create();

		$this->assertSame( 502, $refusal->getCode() );
		$this->assertStringContainsString( 'могло выполниться', $refusal->getMessage() );

		$this->marketplace->lost = [];

		$this->assertStringContainsString( 'ответа не было', $this->refused_create()->getMessage() );
		$this->assertSame( 1, $this->calls( 'create_shipment' ) );
	}

	/**
	 * A failure the classifier does not know stays a 502 with the generic sentence.
	 *
	 * @return void
	 */
	public function test_an_unknown_failure_stays_a_502(): void {
		$this->marketplace->failures['create_shipment'] = new \RuntimeException( 'network' );

		$refusal = $this->refused_create();

		$this->assertSame( 502, $refusal->getCode() );
		$this->assertStringContainsString( 'Маркетплейс не ответил', $refusal->getMessage() );
	}

	/**
	 * A request that never left the site stays a 502 and frees its claim.
	 *
	 * @return void
	 */
	public function test_an_unsent_failure_stays_a_502_and_frees_the_claim(): void {
		$this->marketplace->failures['create_shipment'] = Fake_Remote_Exception::of( Remote_Error::RETRY, 'held back', null, false );

		$this->assertSame( 502, $this->refused_create()->getCode() );

		$this->marketplace->failures = [];
		$this->shipment_service()->create( $this->account(), 'Понедельник' );

		$this->assertSame( 2, $this->calls( 'create_shipment' ) );
	}

	/**
	 * A throttle keeps its own 429 and the sentence to wait.
	 *
	 * @return void
	 */
	public function test_a_throttle_stays_a_429(): void {
		$this->marketplace->failures['create_shipment'] = Fake_Remote_Exception::of( Remote_Error::THROTTLE, 'slow', 30 );

		$refusal = $this->refused_create();

		$this->assertSame( 429, $refusal->getCode() );
		$this->assertStringContainsString( 'ограничил число запросов', $refusal->getMessage() );

		$this->marketplace->failures = [];
		$this->shipment_service()->create( $this->account(), 'Понедельник' );

		$this->assertSame( 2, $this->calls( 'create_shipment' ), 'A throttled creation is sent again.' );
	}

	/**
	 * The card's case: a document the marketplace refuses with a reason answers 422 with that reason, whether the adapter
	 * throws a Shipment_Refused of its own or the classifier knows the throw.
	 *
	 * @return void
	 */
	public function test_a_refused_document_answers_422_with_the_reason(): void {
		$this->marketplace->shipments['S-1'] = Fake_Shipment_Marketplace::remote_shipment( 'Первая', false );
		$this->refresh();
		$key = Wpdb_Shipment_Store::key( 'S-1' );

		foreach ( [
			new Shipment_Refused( 'Документ ещё не сформирован.', 502 ),
			Fake_Remote_Exception::of( Remote_Error::FAIL, 'Документ ещё не сформирован.' ),
		] as $failure ) {
			$this->marketplace->failures['shipment_document'] = $failure;

			try {
				$this->shipment_service()->document( $this->account(), $key, 'qr' );
				$this->fail( 'The document must be refused.' );
			} catch ( Shipment_Refused $e ) {
				$this->assertSame( 422, $e->getCode() );
				$this->assertSame( 'Документ ещё не сформирован.', $e->getMessage() );
			}
		}
	}

	/**
	 * A document read that got no answer stays a 502 with the read's own sentence.
	 *
	 * @return void
	 */
	public function test_a_lost_document_answer_stays_a_502(): void {
		$this->marketplace->shipments['S-1']          = Fake_Shipment_Marketplace::remote_shipment( 'Первая', false );
		$this->marketplace->failures['shipment_document'] = new \RuntimeException( 'network' );
		$this->refresh();

		try {
			$this->shipment_service()->document( $this->account(), Wpdb_Shipment_Store::key( 'S-1' ), 'qr' );
			$this->fail( 'The document must be refused.' );
		} catch ( Shipment_Refused $e ) {
			$this->assertSame( 502, $e->getCode() );
			$this->assertSame( 'Маркетплейс не ответил. Повторите позже.', $e->getMessage() );
		}
	}

	/**
	 * The lists of the shipping dialog answer a refusal the same way: no 5xx, and the dialog reads the sentence.
	 *
	 * @return void
	 */
	public function test_a_refused_shipping_list_shows_the_reason(): void {
		$this->marketplace->shipments['S-1'] = Fake_Shipment_Marketplace::remote_shipment( 'Первая' );
		$this->refresh();

		foreach ( [
			[ new Shipment_Refused( 'В поставке нет заказов.', 502 ), 'В поставке нет заказов.' ],
			[ new Shipment_Refused( 'В поставке нет заказов.', 409 ), 'В поставке нет заказов.' ],
			[ Fake_Remote_Exception::of( Remote_Error::FAIL, 'В поставке нет заказов.' ), 'В поставке нет заказов.' ],
			[ Fake_Remote_Exception::of( Remote_Error::FAIL, '' ), 'Маркетплейс отказал и не назвал причину.' ],
			[ Fake_Remote_Exception::of( Remote_Error::THROTTLE, 'slow', 30 ), 'Маркетплейс ограничил число запросов. Повторите через несколько минут.' ],
			[ new \RuntimeException( 'network' ), 'Маркетплейс не ответил. Повторите позже.' ],
		] as list( $failure, $sentence ) ) {
			$this->marketplace->failures['shipping_options'] = $failure;

			try {
				$this->provider()->get_field_options(
					$this->context(),
					'shipping',
					'point',
					[
						'row_id' => $this->row_id( 'S-1' ),
						'search' => '',
						'cursor' => '',
					]
				);
				$this->fail( 'The list must be refused.' );
			} catch ( Action_State_Exception $e ) {
				$this->assertSame( $sentence, $e->getMessage() );
			}
		}
	}

	/**
	 * @param string $name Name of the new shipment.
	 * @return Shipment_Refused The refusal of a creation.
	 */
	private function refused_create( string $name = 'Понедельник' ): Shipment_Refused {
		try {
			$this->shipment_service()->create( $this->account(), $name );
		} catch ( Shipment_Refused $e ) {
			return $e;
		}

		$this->fail( 'The creation must be refused.' );
	}

	/**
	 * @param string $method Remote method.
	 * @return int How often it was called.
	 */
	private function calls( string $method ): int {
		return count( array_keys( $this->marketplace->remote, $method, true ) );
	}
}
