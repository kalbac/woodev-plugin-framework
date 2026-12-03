<?php
/**
 * The merchant's sentences about the parts of an account's access.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Shared;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Account\Account_Part;
use Woodev\Framework\Marketplace\Account\Part_State;

defined( 'ABSPATH' ) || exit;

/**
 * Every screen that holds something back because of a part says it with these sentences: the marketplace's own one and the
 * plugin's ({@see Part_State}), so the settings, the tables, the order screens and the diagnostics read the same.
 *
 * @since 2.1.36
 */
final class Part_Text {
	/**
	 * Name of a part.
	 *
	 * @since 2.1.36
	 *
	 * @param string $part One of {@see Account_Part}.
	 * @return string
	 */
	public static function label( string $part ): string {
		$labels = [
			Account_Part::PUBLICATION => __( 'Публикация', 'woodev-plugin-framework' ),
			Account_Part::STOCK       => __( 'Остатки', 'woodev-plugin-framework' ),
			Account_Part::PRICES      => __( 'Цены', 'woodev-plugin-framework' ),
			Account_Part::ORDERS      => __( 'Заказы', 'woodev-plugin-framework' ),
		];

		return $labels[ $part ] ?? $part;
	}

	/**
	 * Why the account may not use a part now.
	 *
	 * @since 2.1.36
	 *
	 * @param Account $account Account.
	 * @param string  $part    One of {@see Account_Part}; empty for work that belongs to no part.
	 * @return string The sentence; empty when the part is open.
	 */
	public static function refusal( Account $account, string $part ): string {
		if ( '' === $part || $account->allows_part( $part ) ) {
			return '';
		}

		return self::closed( $account->part_state( $part ) );
	}

	/**
	 * Why a part that is not open is held back: the marketplace refuses it, or the merchant has not switched an unknown one on.
	 *
	 * @since 2.1.36
	 *
	 * @param Part_State $state State of a closed part.
	 * @return string
	 */
	public static function closed( Part_State $state ): string {
		$label = self::label( $state->part() );

		if ( Part_State::UNKNOWN === $state->state() ) {
			/* translators: 1: name of a part of the account's access, like «Остатки», 2: what the seller needs for it. */
			return sprintf( __( 'Раздел «%1$s» выключен: проверить доступ к нему нельзя. %2$s Если условие выполнено, включите раздел в настройках аккаунта.', 'woodev-plugin-framework' ), $label, self::sentence( $state->note() ) );
		}

		/* translators: 1: name of a part of the account's access, like «Остатки», 2: why it is closed. */
		return trim( sprintf( __( 'Раздел «%1$s» для этого аккаунта закрыт. %2$s', 'woodev-plugin-framework' ), $label, self::reason( $state ) ) );
	}

	/**
	 * Why any of several parts is not open, one sentence per part.
	 *
	 * @since 2.1.36
	 *
	 * @param Account  $account Account.
	 * @param string[] $parts   Part names.
	 * @return string Empty when every part is open.
	 */
	public static function refusals( Account $account, array $parts ): string {
		$sentences = [];

		foreach ( $parts as $part ) {
			$sentences[] = self::refusal( $account, $part );
		}

		return implode( ' ', array_filter( array_unique( $sentences ) ) );
	}

	/**
	 * Why the marketplace refuses the parts it refuses, for the connection line; the parts the merchant switches himself are not
	 * refusals.
	 *
	 * @since 2.1.36
	 *
	 * @param Account $account Account.
	 * @return string Empty when the marketplace refuses nothing.
	 */
	public static function marketplace_refusals( Account $account ): string {
		$refused = [];

		foreach ( $account->part_states() as $state ) {
			if ( Part_State::REFUSED === $state->state() ) {
				$refused[] = $state->part();
			}
		}

		return self::refusals( $account, $refused );
	}

	/**
	 * What the diagnostics say about a part.
	 *
	 * @since 2.1.36
	 *
	 * @param Account $account Account.
	 * @param string  $part    One of {@see Account_Part}.
	 * @return string
	 */
	public static function summary( Account $account, string $part ): string {
		$state = $account->part_state( $part );

		if ( null === $state ) {
			return __( 'Доступ ещё не проверялся', 'woodev-plugin-framework' );
		}

		if ( Part_State::AVAILABLE === $state->state() ) {
			return __( 'Доступен', 'woodev-plugin-framework' );
		}

		if ( Part_State::REFUSED === $state->state() ) {
			/* translators: %s: why the part is closed. */
			return trim( sprintf( __( 'Закрыт. %s', 'woodev-plugin-framework' ), self::reason( $state ) ) );
		}

		$switch = $account->allows_part( $part )
			? __( 'Проверить нельзя, включён вами.', 'woodev-plugin-framework' )
			: __( 'Проверить нельзя, выключен.', 'woodev-plugin-framework' );

		return trim( $switch . ' ' . self::sentence( $state->note() ) );
	}

	/**
	 * The marketplace's sentence and the plugin's, in that order.
	 *
	 * @param Part_State $state State.
	 * @return string
	 */
	private static function reason( Part_State $state ): string {
		return trim( self::sentence( $state->marketplace_message() ) . ' ' . self::sentence( $state->note() ) );
	}

	/**
	 * Ends a text with a full stop, so two of them read as two sentences.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function sentence( string $text ): string {
		return '' === $text || preg_match( '/[.!?…»]$/u', $text ) ? $text : $text . '.';
	}
}
