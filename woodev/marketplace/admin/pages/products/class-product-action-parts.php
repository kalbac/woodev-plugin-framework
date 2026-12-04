<?php
/**
 * Which access part each action on products and cards needs.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Pages\Products;

use Woodev\Framework\Admin\Records\Activity_Normalizer;
use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Account\Account_Part;
use Woodev\Framework\Marketplace\Admin\Shared\Part_Text;

defined( 'ABSPATH' ) || exit;

/**
 * The actions of the product table, the card list and the product screen that reach a part of the account's access. While the
 * part is closed the action stays on screen, switched off, with the reason.
 *
 * @since 2.1.37
 */
final class Product_Action_Parts {
	/**
	 * Longest account line the records engine accepts.
	 */
	private const MAX_LINE_LENGTH = Activity_Normalizer::MAX_TEXT_LENGTH;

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
	 * @since 2.1.37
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
	 * The account line of a records table with the refused actions blocked. Each blocked action carries the whole reason of its
	 * own part; the line's sentence adds every reason while they fit, and otherwise only names the closed parts.
	 *
	 * @since 2.1.37
	 *
	 * @param Account             $account  Account.
	 * @param array<string,mixed> $line     Account activity of the table.
	 * @param string[]            $declared Action ids the table's definition declares.
	 * @return array<string,mixed>
	 */
	public static function account_line( Account $account, array $line, array $declared ): array {
		$reasons = [];
		$parts   = [];

		foreach ( $declared as $action ) {
			$reason = self::refusal( $account, $action );

			if ( null !== $reason ) {
				$reasons[ $action ]              = $reason;
				$parts[ self::PARTS[ $action ] ] = Part_Text::label( self::PARTS[ $action ] );
			}
		}

		if ( [] === $reasons ) {
			return $line;
		}

		$line['blocked_actions'] = array_values( array_unique( array_merge( $line['blocked_actions'], array_keys( $reasons ) ) ) );
		$line['blocked_reasons'] = $reasons;
		$line['text']            = self::line_text( $line['text'], array_unique( array_values( $reasons ) ), array_values( $parts ) );

		return $line;
	}

	/**
	 * The sentence of the account line.
	 *
	 * @param string   $own     What the table already said.
	 * @param string[] $reasons Reasons of the closed parts.
	 * @param string[] $parts   Names of the closed parts.
	 * @return string
	 */
	private static function line_text( string $own, array $reasons, array $parts ): string {
		$full = trim( $own . ' ' . implode( ' ', $reasons ) );

		if ( mb_strlen( $full ) <= self::MAX_LINE_LENGTH ) {
			return $full;
		}

		/* translators: %s: names of the closed access parts. */
		$short = sprintf( __( 'Закрыты разделы доступа: %s. Причина написана у каждой выключенной кнопки.', 'woodev-plugin-framework' ), implode( ', ', $parts ) );

		return self::shortened( trim( $own . ' ' . $short ) );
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
