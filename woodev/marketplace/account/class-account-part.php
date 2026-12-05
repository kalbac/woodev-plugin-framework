<?php
/**
 * The parts a marketplace splits a seller's access into.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Account;

defined( 'ABSPATH' ) || exit;

/**
 * Names of the parts of an account's access ({@see Account_Parts}). A tariff, a subscription or the status of the seller may close
 * one part and leave the others open.
 *
 * @since 2.1.38
 */
final class Account_Part {
	/**
	 * Cards and files sent to the marketplace, the results of those sends, the catalogue they are built from and the import.
	 *
	 * @since 2.1.38
	 */
	public const PUBLICATION = 'publication';

	/**
	 * Stock: the sends and the daily read-back.
	 *
	 * @since 2.1.38
	 */
	public const STOCK = 'stock';

	/**
	 * Prices, and the list of the cabinet's cards (the list the linking walks).
	 *
	 * @since 2.1.38
	 */
	public const PRICES = 'prices';

	/**
	 * Orders: the poll, the actions on an order, labels, shipments.
	 *
	 * @since 2.1.38
	 */
	public const ORDERS = 'orders';

	/**
	 * Lists every part, in the order the screens show them.
	 *
	 * @since 2.1.38
	 *
	 * @return string[]
	 */
	public static function all(): array {
		return [ self::PUBLICATION, self::STOCK, self::PRICES, self::ORDERS ];
	}

	/**
	 * Name of the account setting that holds the merchant's own switch of a part whose access is unknown.
	 *
	 * @since 2.1.38
	 *
	 * @param string $part One of the class constants.
	 * @return string
	 */
	public static function switch_key( string $part ): string {
		return 'part_' . $part . '_switch';
	}
}
