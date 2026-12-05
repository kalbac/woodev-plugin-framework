<?php
/**
 * The «Проверить доступ» tool.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Admin\Pages\Tools;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Account\Account_Part;
use Woodev\Framework\Marketplace\Admin\Shared\Part_Text;
use Woodev\Framework\Marketplace\Capabilities\Marketplace_Adapter;
use Woodev\Framework\Marketplace\Data\Wpdb_Account_Store;
use Woodev\Framework\Marketplace\Jobs\Part_Check;
use Woodev\Framework\Settings\Settings_Action_Result;

defined( 'ABSPATH' ) || exit;

/**
 * Asks the marketplace now which parts of the account's access it serves, and answers with the state of every part. The page
 * offers it only for an adapter that answers about parts.
 *
 * @since 2.1.38
 */
final class Check_Access_Tool {
	/**
	 * Tool id.
	 */
	public const ID = 'check_access';

	/**
	 * Builds the tool.
	 *
	 * @since 2.1.38
	 *
	 * @param Wpdb_Account_Store  $accounts Accounts.
	 * @param Marketplace_Adapter $adapter  Adapter.
	 * @return Tool
	 */
	public static function create( Wpdb_Account_Store $accounts, Marketplace_Adapter $adapter ): Tool {
		$marketplace = $adapter->settings_descriptor()->marketplace_name();
		$check       = new Part_Check( $accounts, $adapter );

		return Tool::create(
			self::ID,
			__( 'Проверить доступ', 'woodev-plugin-framework' ),
			/* translators: %s: marketplace name. */
			sprintf( __( 'Спрашивает %s, какие разделы доступны аккаунту: публикация, остатки, цены и заказы. Плагин проверяет это и сам, раз в день.', 'woodev-plugin-framework' ), $marketplace ),
			__( 'Проверить доступ', 'woodev-plugin-framework' ),
			static function (): string {
				return __( 'Настройки и товары не изменятся: обновятся только состояния разделов.', 'woodev-plugin-framework' );
			},
			static function ( int $account_id ) use ( $accounts, $check ): Settings_Action_Result {
				return self::run( $accounts, $check, $account_id );
			}
		);
	}

	/**
	 * Asks, stores and reports.
	 *
	 * @param Wpdb_Account_Store $accounts   Accounts.
	 * @param Part_Check         $check      Check.
	 * @param int                $account_id Account.
	 * @return Settings_Action_Result
	 */
	private static function run( Wpdb_Account_Store $accounts, Part_Check $check, int $account_id ): Settings_Action_Result {
		$account = $accounts->get( $account_id );

		if ( null === $account ) {
			return Settings_Action_Result::failure( __( 'Аккаунт не найден или выключен.', 'woodev-plugin-framework' ) );
		}

		$held = $check->seconds_left( $account );

		if ( $held > 0 ) {
			return Settings_Action_Result::failure( self::held_sentence( $held ) );
		}

		$stored = [] === $check->run( $account ) ? null : $accounts->get( $account_id );

		if ( null === $stored ) {
			return Settings_Action_Result::failure( __( 'Узнать состояние разделов не получилось: прежние состояния сохранены. Повторите позже.', 'woodev-plugin-framework' ) );
		}

		return Settings_Action_Result::success( self::summary( $stored ) );
	}

	/**
	 * Why nothing is asked yet, and when it may be.
	 *
	 * @param int $seconds Seconds the question is still held back.
	 * @return string
	 */
	private static function held_sentence( int $seconds ): string {
		/* translators: %d: minutes. */
		return sprintf( __( 'Маркетплейс сейчас не отвечает на этот вопрос или просит подождать: прежние состояния разделов сохранены. Повторить можно через %d мин.', 'woodev-plugin-framework' ), (int) ceil( $seconds / MINUTE_IN_SECONDS ) );
	}

	/**
	 * The state of every part in one message.
	 *
	 * @param Account $account Account.
	 * @return string
	 */
	private static function summary( Account $account ): string {
		$lines = [];

		foreach ( Account_Part::all() as $part ) {
			$lines[] = Part_Text::label( $part ) . ': ' . Part_Text::summary( $account, $part );
		}

		return implode( ' ', $lines );
	}
}
