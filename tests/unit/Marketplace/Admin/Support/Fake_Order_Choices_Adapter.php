<?php
/**
 * A marketplace whose orders have their own choices and deadlines, scripted.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Admin\Support;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Admin\Order\Order_Action_Options;
use Woodev\Framework\Marketplace\Admin\Order\Order_Deadline;
use Woodev\Framework\Marketplace\Admin\Order\Order_Deadlines;
use Woodev\Framework\Marketplace\Admin\Order\Seller_Action;
use Woodev\Framework\Marketplace\Admin\Order\Seller_Action_Field;

/**
 * {@see Fake_Seller_Adapter} with «Выбрать время курьера» (order and unit): its «Время» is listed per order, its «Склад» by
 * account.
 */
class Fake_Order_Choices_Adapter extends Fake_Seller_Adapter implements Order_Action_Options, Order_Deadlines {
	/**
	 * Order id => its courier times.
	 *
	 * @var array<int,string[]>
	 */
	public $times = [];

	/**
	 * Order id => its deadline.
	 *
	 * @var array<int,Order_Deadline>
	 */
	public $deadlines = [];

	/**
	 * Order ids whose choices were asked for.
	 *
	 * @var int[]
	 */
	public $asked = [];

	/**
	 * @return Seller_Action[]
	 */
	public function seller_actions(): array {
		return array_merge(
			parent::seller_actions(),
			[
				new Seller_Action(
					'courier',
					'Выбрать время курьера',
					[ Seller_Action::ORDER, Seller_Action::UNIT ],
					[
						'fields' => [
							new Seller_Action_Field( 'time', 'Время', Seller_Action_Field::SELECT, [ 'options_source' => true ] ),
							new Seller_Action_Field( 'batch', 'Склад', Seller_Action_Field::SELECT, [ 'options_source' => true ] ),
						],
					]
				),
			]
		);
	}

	/**
	 * @param Account   $account   Account.
	 * @param \WC_Order $order     Order.
	 * @param string    $action_id Action.
	 * @param string    $field_id  Field.
	 * @param string    $search    Search.
	 * @return array<int,array{value:string,label:string}>|null
	 */
	public function order_field_options( Account $account, \WC_Order $order, string $action_id, string $field_id, string $search ): ?array {
		if ( 'time' !== $field_id ) {
			return null;
		}

		$this->asked[] = $order->get_id();

		return array_map(
			static function ( string $time ): array {
				return [
					'value' => $time,
					'label' => $time,
				];
			},
			$this->times[ $order->get_id() ] ?? []
		);
	}

	/**
	 * @param \WC_Order $order Order.
	 * @return Order_Deadline|null
	 */
	public function order_deadline( \WC_Order $order ): ?Order_Deadline {
		return $this->deadlines[ $order->get_id() ] ?? null;
	}
}
