<?php
/**
 * Which access part each action on products and cards needs.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Pages\Products;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Account\Account_Part;
use Woodev\Framework\Marketplace\Admin\Shared\Part_Text;

defined( 'ABSPATH' ) || exit;

/**
 * The actions of the product table, the card list and the product screen that reach a part of the account's access. While the
 * part is closed the action stays on screen, switched off, with the reason.
 *
 * @since 2.1.36
 */
final class Product_Action_Parts {
	/**
	 * Longest account line the records engine accepts.
	 */
	private const MAX_LINE_LENGTH = 500;

	/**
	 * The part of each action that needs one.
	 */
	private const PARTS = [
		Site_Products_Bulk::EXPORT               => Account_Part::PUBLICATION,
		Site_Products_Bulk::ARCHIVE              => Account_Part::PUBLICATION,
		Site_Products_Bulk::SEND_STOCK           => Account_Part::STOCK,
		Site_Products_Bulk::SEND_PRICE           => Account_Part::PRICES,
		Site_Products_Bulk::PULL_PRICES          => Account_Part::PRICES,
		Site_Products_Bulk::LINK_BY_ARTICLE      => Account_Part::PRICES,
		Remote_Cards_Definition::REFRESH         => Account_Part::PRICES,
		Remote_Cards_Definition::IMPORT          => Account_Part::PUBLICATION,
		Remote_Cards_Definition::IMPORT_SELECTED => Account_Part::PUBLICATION,
	];

	/**
	 * Why the action cannot run on this account because of its part.
	 *
	 * @since 2.1.36
	 *
	 * @param Account $account Account.
	 * @param string  $action  Action id.
	 * @return string|null Null when the action needs no part, or its part is open.
	 */
	public static function refusal( Account $account, string $action ): ?string {
		$part = self::PARTS[ $action ] ?? null;

		if ( null === $part ) {
			return null;
		}

		$reason = Part_Text::refusal( $account, $part );

		return '' === $reason ? null : $reason;
	}

	/**
	 * The account line of a records table with the refused actions blocked and their reasons added.
	 *
	 * @since 2.1.36
	 *
	 * @param Account             $account  Account.
	 * @param array<string,mixed> $line     Account activity of the table.
	 * @param string[]            $declared Action ids the table's definition declares.
	 * @return array<string,mixed>
	 */
	public static function account_line( Account $account, array $line, array $declared ): array {
		$blocked = [];
		$reasons = [];

		foreach ( $declared as $action ) {
			$reason = self::refusal( $account, $action );

			if ( null !== $reason ) {
				$blocked[]          = $action;
				$reasons[ $reason ] = $reason;
			}
		}

		if ( [] === $blocked ) {
			return $line;
		}

		$line['blocked_actions'] = array_values( array_unique( array_merge( $line['blocked_actions'], $blocked ) ) );
		$line['text']            = self::shortened( trim( $line['text'] . ' ' . implode( ' ', $reasons ) ) );

		return $line;
	}

	/**
	 * Cuts a line the records engine would refuse as too long.
	 *
	 * @param string $text Line.
	 * @return string
	 */
	private static function shortened( string $text ): string {
		return mb_strlen( $text ) > self::MAX_LINE_LENGTH ? mb_substr( $text, 0, self::MAX_LINE_LENGTH - 1 ) . '…' : $text;
	}
}
