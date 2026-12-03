<?php
/**
 * A marketplace whose orders have deadlines.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Order;

defined( 'ABSPATH' ) || exit;

/**
 * An optional interface of the adapter: the deadline an order waits for. It is shown under the status in the «Заказы» table and as
 * a row of the order's details box. The framework only shows it: nothing is done when it passes.
 *
 * @since 2.1.36
 */
interface Order_Deadlines {
	/**
	 * Tells which deadline an order has now. Read from what the plugin stored: the table asks for every row, so it must not call the
	 * marketplace.
	 *
	 * @since 2.1.36
	 *
	 * @param \WC_Order $order A marketplace order.
	 * @return Order_Deadline|null Null when nothing is waiting for the seller.
	 */
	public function order_deadline( \WC_Order $order ): ?Order_Deadline;
}
