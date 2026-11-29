<?php
/**
 * Writes a whole grouped order in one call.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Orders;

defined( 'ABSPATH' ) || exit;

/**
 * Optional: an {@see Order_Writer} implements it when it can write every member of one group under a single
 * claim, so the order takes its first real status — and WooCommerce's «New order» e-mail — once, after every
 * line of the poll is in it (#2081).
 *
 * A writer without it takes one member per call ({@see Order_Writer::upsert_member()}): the first call of a
 * new cart gives the order its status with that member's line alone, and the e-mail lists one item of many.
 * A marketplace of grouped orders whose poll reads a whole cart at once hands the batch to this contract
 * when the writer implements it, and keeps the per-member loop only as the fallback for an older framework.
 *
 * @since 2.1.30
 */
interface Group_Order_Writer {
	/**
	 * Writes every member of one grouped order as one WooCommerce order, in one claim.
	 *
	 * The members are applied in the given order under the same rules as {@see Order_Writer::upsert_member()}:
	 * a snapshot older than the stored one is ignored, a cancelled member stays cancelled and contributes no
	 * line, and the delivery data of the last accepted member that carries any travels with the order. The
	 * order takes its mapped status once, after all members are folded, so a new order's first status — and
	 * the e-mail WooCommerce sends on it — sees every line the batch brought.
	 *
	 * @since 2.1.30
	 *
	 * @param Order_DTO[] $members Members of one group of one account, in arrival order; at least one.
	 * @param Status_Map  $map     Status mapping.
	 * @return \WC_Order
	 * @throws \InvalidArgumentException When the batch is empty or mixes accounts or groups.
	 * @throws Order_Claim_Exception When another writer holds the row, or the claim was lost mid-write.
	 */
	public function upsert_members( array $members, Status_Map $map ): \WC_Order;
}
