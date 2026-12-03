<?php
/**
 * The choices of a seller action's list fields that differ from order to order.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Order;

use Woodev\Framework\Marketplace\Account\Account;

defined( 'ABSPATH' ) || exit;

/**
 * Optional companion of {@see Seller_Actions}, beside {@see Seller_Action_Options}, for a list field whose choices belong to one
 * order: the times a courier can take this order, say. It is asked for the order a dialog was opened for — from a row of the
 * «Заказы» table, from a row of one unit and from the order screen. A bulk dialog has no single order, so it never asks here.
 *
 * As with {@see Seller_Action_Options}, the list is read from what the plugin stored, so opening a dialog never calls the
 * marketplace. A choice that has gone stale is turned down when the action is run, and read again by the refresh after it.
 *
 * The chosen value is judged by {@see Seller_Actions::check_seller_input()}, which receives the order: a request can carry any
 * value, one of another order included.
 *
 * @since 2.1.36
 */
interface Order_Action_Options {
	/**
	 * Lists the choices of one field for one order.
	 *
	 * @since 2.1.36
	 *
	 * @param Account   $account   Account of the order.
	 * @param \WC_Order $order     The order the dialog is opened for.
	 * @param string    $action_id Id of a declared action.
	 * @param string    $field_id  Id of one of its fields.
	 * @param string    $search    What the merchant typed to narrow the list; empty for all.
	 * @return array<int,array{value:string,label:string}>|null At most 100 choices, empty when the order has none. A value holds
	 *                                                          letters, digits, `_ . : -` only. Null for a field whose choices do
	 *                                                          not depend on the order: {@see Seller_Action_Options} is asked
	 *                                                          instead.
	 */
	public function order_field_options( Account $account, \WC_Order $order, string $action_id, string $field_id, string $search ): ?array;
}
