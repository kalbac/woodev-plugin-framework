<?php
/**
 * What the access parts do to the settings of an account.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Settings;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Account\Account_Part;
use Woodev\Framework\Marketplace\Account\Part_State;
use Woodev\Framework\Marketplace\Feed\Feed_Lifecycle;
use Woodev\Framework\Marketplace\Admin\Shared\Part_Text;
use Woodev\Framework\Marketplace\Sync\Stock_Model;

defined( 'ABSPATH' ) || exit;

/**
 * A part the marketplace refuses keeps its settings on the account's tab, switched off with the reason. A part whose access
 * cannot be read gets a switch of its own, with the requirement under it, in the group «Доступ». An account without stored parts
 * gets nothing.
 *
 * @since 2.1.38
 */
final class Part_Fields {
	/**
	 * The settings of each part, by field name.
	 */
	private const SETTINGS = [
		Account_Part::PUBLICATION => [ 'import_enabled', Feed_Lifecycle::AUTO_ADD, Feed_Lifecycle::EXCLUDED_CATEGORIES ],
		Account_Part::STOCK       => [ 'warehouse_id', 'oversize_warehouse_id', 'stock_mode', Stock_Model::UNMANAGED_SETTING ],
		Account_Part::PRICES      => [ 'price_direction' ],
		Account_Part::ORDERS      => [ 'orders_enabled', Order_Status_Options::FIELD ],
	];

	/**
	 * The part whose switch a field is.
	 *
	 * @since 2.1.38
	 *
	 * @param string $field Field name.
	 * @return string|null Null when the field is no switch of a part.
	 */
	public static function part_of_switch( string $field ): ?string {
		foreach ( Account_Part::all() as $part ) {
			if ( Account_Part::switch_key( $part ) === $field ) {
				return $part;
			}
		}

		return null;
	}

	/**
	 * Adds the switches of an account's unknown parts and switches off the settings of its refused ones. Called after the
	 * account's other settings are registered.
	 *
	 * @since 2.1.38
	 *
	 * @param Settings_Handler $handler Handler.
	 * @param string           $key     Account block key.
	 * @param Account          $account Account.
	 * @return void
	 */
	public static function apply( Settings_Handler $handler, string $key, Account $account ): void {
		foreach ( $account->part_states() as $state ) {
			if ( Part_State::UNKNOWN === $state->state() ) {
				self::add_switch( $handler, $key, $state );
			} elseif ( Part_State::REFUSED === $state->state() ) {
				self::switch_off( $handler, $key, $state->part(), Part_Text::refusal( $account, $state->part() ) );
			}
		}
	}

	/**
	 * Ids of the switches of an account's unknown parts.
	 *
	 * @since 2.1.38
	 *
	 * @param string  $key     Account block key.
	 * @param Account $account Account.
	 * @return string[]
	 */
	public static function switch_ids( string $key, Account $account ): array {
		$ids = [];

		foreach ( $account->part_states() as $state ) {
			if ( Part_State::UNKNOWN === $state->state() ) {
				$ids[] = Accounts_Sections::setting_id( $key, Account_Part::switch_key( $state->part() ) );
			}
		}

		return $ids;
	}

	/**
	 * Adds the switch of one unknown part.
	 *
	 * @param Settings_Handler $handler Handler.
	 * @param string           $key     Account block key.
	 * @param Part_State       $state   State.
	 * @return void
	 */
	private static function add_switch( Settings_Handler $handler, string $key, Part_State $state ): void {
		Field_Kit::add_toggle(
			$handler,
			Accounts_Sections::setting_id( $key, Account_Part::switch_key( $state->part() ) ),
			Part_Text::label( $state->part() ),
			false,
			trim( $state->note() . ' ' . __( 'Проверить доступ к этому разделу нельзя. Пока переключатель выключен, плагин с ним не работает.', 'woodev-plugin-framework' ) )
		);
	}

	/**
	 * The settings of a part; the prices also own the account's price rule and the switch that shows it.
	 *
	 * @param string $part Part.
	 * @return string[]
	 */
	private static function settings_of( string $part ): array {
		if ( Account_Part::PRICES !== $part ) {
			return self::SETTINGS[ $part ];
		}

		return array_merge( self::SETTINGS[ $part ], [ Accounts_Sections::OVERRIDE_PRICES ], array_keys( Shared_Fields::PRICE_RULE_FIELDS ) );
	}

	/**
	 * Switches off the settings of a refused part, with the reason under each.
	 *
	 * @param Settings_Handler $handler Handler.
	 * @param string           $key     Account block key.
	 * @param string           $part    Part.
	 * @param string           $reason  Reason.
	 * @return void
	 */
	private static function switch_off( Settings_Handler $handler, string $key, string $part, string $reason ): void {
		foreach ( self::settings_of( $part ) as $field ) {
			$setting = $handler->get_setting( Accounts_Sections::setting_id( $key, $field ) );
			$control = null === $setting ? null : $setting->get_control();

			if ( null !== $control ) {
				$control->set_disabled( true, $reason );
			}
		}
	}
}
