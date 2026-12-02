<?php
/**
 * What the adapter has to tell the merchant about a product the import has just linked.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Flows;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Catalog\Card_Content;

defined( 'ABSPATH' ) || exit;

/**
 * An **optional** part of a marketplace adapter, next to {@see Card_Importer}: the adapter implements it when a card can come with
 * something the merchant should fix at the product (Wildberries: a card with zero weight). The importer asks once the card is linked and
 * adds the sentences to the card's import note, which «Карточки на маркетплейсе» shows beside the card. An adapter that does not implement
 * it imports as before.
 *
 * The method reads the product and the card and nothing else: no request to the marketplace. An adapter that also keeps its own
 * {@see \Woodev\Framework\Marketplace\Admin\Shared\Link_Notes} may store the same fact there from this method, so the note shows at the
 * product too.
 *
 * @since 2.1.34
 */
interface Import_Product_Notes {
	/**
	 * Returns what the merchant should know about a product made or linked from a card.
	 *
	 * @since 2.1.34
	 *
	 * @param Account      $account Account.
	 * @param Card_Content $content The card, read whole.
	 * @param \WC_Product  $product The linked product (a variation for a card of a group).
	 * @return string[] Plain sentences, already translated; empty when there is nothing to say.
	 */
	public function import_product_notes( Account $account, Card_Content $content, \WC_Product $product ): array;
}
