<?php
/**
 * The number a merchant knows a posting by.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Shared;

defined( 'ABSPATH' ) || exit;

/**
 * An optional capability of the adapter. The «Заказы» table shows the registry key of a posting in its posting column, and that is
 * the marketplace's number only for a marketplace that keys a posting by it (Ozon). A grouped marketplace keys a row by the group
 * (Wildberries: `orderUid:склад`), while the merchant knows the posting by the numbers of its members (the assembly tasks). With
 * this interface the adapter says what the column shows, and the table's search finds a row by the key and by any member id. The
 * column is then not sortable: the rows are ordered in SQL by the key, which is not what the merchant reads.
 *
 * The method is named apart from `Order_Canceller::posting_number( WC_Order )`, so one adapter can carry both.
 *
 * @since 2.1.34
 */
interface Posting_Numbers {
	/**
	 * Names a posting for the table's posting column.
	 *
	 * @since 2.1.34
	 *
	 * @param string   $external_key The registry key of the posting.
	 * @param string[] $member_ids   Ids of the members the row holds, cancelled ones included; empty for a one-order posting.
	 * @return string What the merchant reads; an empty string shows the key.
	 */
	public function posting_column_text( string $external_key, array $member_ids ): string;
}
