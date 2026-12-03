<?php
/**
 * Unmanaged stock interface file.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Optional, on a {@see \Woodev\Framework\Marketplace\Capabilities\Marketplace_Adapter}: a product without stock management is a
 * stock source too. While it is in stock (a backorder included) the account's number «Количество для товаров без учёта
 * остатков» is sent, out of stock 0 ({@see Stock_Model}). The account settings offer the number.
 *
 * Without it such a product sends nothing.
 *
 * @since 2.1.36
 */
interface Unmanaged_Stock {
	/**
	 * The number an account sends until the merchant types another one.
	 *
	 * @since 2.1.36
	 *
	 * @return int Zero or more.
	 */
	public function default_unmanaged_quantity(): int;
}
