<?php
/**
 * The marketplace's say on why the label of one particular order cannot be issued.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Shared;

defined( 'ABSPATH' ) || exit;

/**
 * An optional capability of the adapter (additive, like {@see Label_Readiness}): a marketplace whose label depends on something of the
 * order itself, not on the posting's status (Wildberries: no sticker until the required customs declaration is there), says so here.
 * An order with a reason has its «Этикетка» off with that sentence, on the «Заказы» row and on the order screen, and no label request
 * is made for it ({@see Posting_Action_Gate::label_reason()}). It is asked for a posting that is not finished; its sentence goes before
 * the ones of {@see Label_Readiness} and {@see Posting_Allowed_Actions}. A label that is already stored is still downloaded.
 *
 * The answer comes from what the plugin has stored, so it never calls the marketplace: it is asked for every row of a list. An
 * exception is caught, written to the debug log and counts as no reason.
 *
 * @since 2.1.36
 */
interface Posting_Label_Refusal {
	/**
	 * Tells why the label of this order cannot be issued.
	 *
	 * @since 2.1.36
	 *
	 * @param \WC_Order $order The order of the posting.
	 * @return string|null Null when there is no reason of the order's own; otherwise the sentence for the merchant, in Russian.
	 */
	public function posting_label_refusal( \WC_Order $order ): ?string;
}
