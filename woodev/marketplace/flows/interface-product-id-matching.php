<?php
/**
 * Matching by WooCommerce id.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Flows;

defined( 'ABSPATH' ) || exit;

/**
 * An **optional** part of an adapter that sells units ({@see Sellable_Units}) and declares {@see Match_Key::product_id()}. Every
 * product has an id, so for an account that matches by it the shop's products with no SKU and no barcode are candidates too
 * ({@see Unit_Product_Source}); the key alone would not make the shop list them, nor count them before a card is read.
 *
 * @since 2.1.36
 */
interface Product_Id_Matching {
	/**
	 * Says whether the cards of an account may be matched by product id. Asked while screens are drawn: no request.
	 *
	 * @since 2.1.36
	 *
	 * @param int $account_id Account.
	 * @return bool
	 */
	public function matches_by_product_id( int $account_id ): bool;
}
