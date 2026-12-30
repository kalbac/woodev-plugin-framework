<?php
/**
 * Stored connection status formatter for marketplace account settings blocks.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Settings;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Account\Account_Store;
use Woodev\Framework\Marketplace\Account\Credential_Limits;
use Woodev\Framework\Marketplace\Account\Health_Result;
use Woodev\Framework\Marketplace\Account\Key_Expiry;
use Woodev\Framework\Marketplace\Admin\Shared\Date_Text;
use Woodev\Framework\Marketplace\Admin\Shared\Part_Text;
use Woodev\Framework\Marketplace\Admin\Shared\Russian_Plural;
use Woodev\Framework\Marketplace\Admin\Diagnostics\Report_Redactor;
use Woodev\Framework\Marketplace\Capabilities\Marketplace_Adapter;
use Woodev\Framework\Marketplace\Data\Wpdb_Account_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Formats the stored connection status (`Woodev_Connection_Result::success()`, `failure()`, or `null` when unchecked)
 * of an account block for `Woodev_Settings_Connection_Status`, reading only local database state and never making
 * remote HTTP calls.
 *
 * @since 2.1.2
 */
final class Account_Status {
	/**
	 * Account store.
	 *
	 * @var Account_Store
	 */
	private $store;

	/**
	 * Marketplace adapter.
	 *
	 * @var Marketplace_Adapter
	 */
	private $adapter;

	/**
	 * Clock (`function (): int`).
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Cached warehouse lists, or null when the reader does not check the saved warehouses.
	 *
	 * @var Warehouse_Options|null
	 */
	private $warehouses;

	/**
	 * Creates the status reader.
	 *
	 * @since 2.1.2
	 *
	 * @param Account_Store          $store      Account store.
	 * @param Marketplace_Adapter    $adapter    Marketplace adapter.
	 * @param callable|null          $clock      `function (): int`, defaults to `time`.
	 * @param Warehouse_Options|null $warehouses Cached warehouse lists; when given, a saved warehouse that the marketplace no longer
	 *                                           offers is reported in the status (@since 2.1.8).
	 */
	public function __construct( Account_Store $store, Marketplace_Adapter $adapter, ?callable $clock = null, ?Warehouse_Options $warehouses = null ) {
		$this->store      = $store;
		$this->adapter    = $adapter;
		$this->clock      = $clock ?? 'time';
		$this->warehouses = $warehouses;
	}

	/**
	 * Returns null for an empty or unchecked block (`Woodev_Settings_Connection_Status` treats null as not configured).
	 *
	 * @since 2.1.2
	 *
	 * @return \Woodev_Connection_Result|null
	 */
	public function empty_block(): ?\Woodev_Connection_Result {
		return null;
	}

	/**
	 * Returns the stored connection status of a saved account, or null when never checked yet.
	 *
	 * @since 2.1.2
	 *
	 * @param Account $account Saved account.
	 * @return \Woodev_Connection_Result|null
	 */
	public function for_account( Account $account ): ?\Woodev_Connection_Result {
		$descriptor  = $this->adapter->settings_descriptor();
		$credentials = $account->credentials();

		if ( ! empty( $credentials[ Wpdb_Account_Store::CREDENTIAL_UNREADABLE ] ) ) {
			return \Woodev_Connection_Result::failure( $descriptor->unreadable_secrets_message() );
		}

		if ( ! $this->has_all_credentials( $credentials ) ) {
			return null;
		}

		$now_ts     = (int) call_user_func( $this->clock );
		$now        = ( new \DateTimeImmutable( '@' . $now_ts ) )->setTimezone( new \DateTimeZone( 'UTC' ) );
		$health     = $this->read_health( $account->id() );
		$expires_at = ( null !== $health ? $health->expires_at() : null ) ?? $account->expires_at();

		if ( null === $health ) {
			if ( null !== $expires_at && Key_Expiry::TIER_EXPIRED === Key_Expiry::tier( $expires_at, $now ) ) {
				return \Woodev_Connection_Result::failure( $this->expiry_warning( $expires_at, $now ) ?? '' );
			}
			return null;
		}

		$secret_fields = $this->adapter->credential_fields()->secrets();
		$secret_vals   = [];
		foreach ( $secret_fields as $field ) {
			if ( isset( $credentials[ $field ] ) && is_string( $credentials[ $field ] ) && '' !== $credentials[ $field ] ) {
				$secret_vals[] = $credentials[ $field ];
			}
		}

		if ( ! $health->is_ok() ) {
			$raw_msg = trim( $health->message() );
			$detail  = '' !== $raw_msg
				? Report_Redactor::redact_text( $raw_msg, $secret_fields, $secret_vals )
				: $this->fallback_error_detail( $health->status(), $descriptor->marketplace_name() );

			return \Woodev_Connection_Result::failure( $detail );
		}

		if ( null !== $expires_at ) {
			$warning = $this->expiry_warning( $expires_at, $now );
			if ( null !== $warning ) {
				return \Woodev_Connection_Result::failure( $warning );
			}
		}

		$gone = $this->unavailable_warehouse_warning( $account );
		if ( null !== $gone ) {
			return \Woodev_Connection_Result::failure( $gone );
		}

		// The OK detail the adapter stored with its last check (redacted); empty when it stored none.
		$stored_ok = trim( Report_Redactor::redact_text( trim( $health->message() ), $secret_fields, $secret_vals ) );

		return $this->connected( $account, $this->connected_detail( $account, $expires_at, $now, $stored_ok ) );
	}

	/**
	 * The result of credentials that passed the check: a success, or a warning when the adapter says they open only part of what
	 * the plugin does ({@see Credential_Limits}) or the marketplace refuses a part of the account's access; the line then says
	 * which and why.
	 *
	 * @since 2.1.28
	 * @since 2.1.38 A refused part makes the line a warning.
	 *
	 * @param Account $account Account, with the credentials that passed.
	 * @param string  $message The line the merchant reads.
	 * @return \Woodev_Connection_Result
	 */
	public function connected( Account $account, string $message ): \Woodev_Connection_Result {
		$health  = $this->adapter->credential_health();
		$refused = Part_Text::marketplace_refusals( $account );

		if ( '' !== $refused ) {
			return \Woodev_Connection_Result::warning( trim( $message . ' ' . $refused ) );
		}

		return $health instanceof Credential_Limits && $health->has_limits( $account )
			? \Woodev_Connection_Result::warning( $message )
			: \Woodev_Connection_Result::success( $message );
	}

	/**
	 * Builds the one-line reason shown when a saved warehouse is no longer among the available ones, so stock is not sent to it.
	 *
	 * Per-product messages stay quiet: this line is the single place that explains it. An empty cache reports nothing.
	 *
	 * @since 2.1.8
	 *
	 * @param Account $account Saved account.
	 * @return string|null Null when every saved warehouse is available or unknown.
	 */
	private function unavailable_warehouse_warning( Account $account ): ?string {
		if ( null === $this->warehouses || $this->adapter->supports( \Woodev\Framework\Marketplace\Capabilities\Capability::NO_WAREHOUSES ) ) {
			return null;
		}

		$gone = [];
		foreach ( [ 'warehouse_id', 'oversize_warehouse_id' ] as $setting ) {
			$id = (int) $account->setting( $setting, 0 );
			if ( $this->warehouses->is_unavailable( $account->id(), $id ) ) {
				$gone[ $id ] = '#' . $id;
			}
		}

		if ( [] === $gone ) {
			return null;
		}

		/* translators: %s: saved warehouse ids, for example «#123». */
		return sprintf( __( 'Склад %s отключён в маркетплейсе — остатки на него не отправляются, на прежних складах остаётся последнее отправленное количество. Выберите другой склад в настройках аккаунта.', 'woodev-plugin-framework' ), implode( ', ', $gone ) );
	}

	/**
	 * Builds the warning/expired message when a key is inside a {@see Key_Expiry} tier (`<= 30` days or expired).
	 *
	 * @since 2.1.2
	 *
	 * @param \DateTimeImmutable $expires_at Expiry timestamp.
	 * @param \DateTimeImmutable $now        Current timestamp.
	 * @return string|null Null when more than 30 days remain.
	 */
	public function expiry_warning( \DateTimeImmutable $expires_at, \DateTimeImmutable $now ): ?string {
		$tier = Key_Expiry::tier( $expires_at, $now );
		if ( null === $tier ) {
			return null;
		}

		$date   = Date_Text::date( $expires_at->getTimestamp() );
		$advice = trim( $this->adapter->settings_descriptor()->key_renewal_advice() );
		$tail   = '' !== $advice ? ' ' . $advice : '';

		if ( Key_Expiry::TIER_EXPIRED === $tier ) {
			/* translators: %s: key expiry date in d.m.Y format. */
			return sprintf( __( 'Срок действия ключа истёк %s.', 'woodev-plugin-framework' ), $date ) . $tail;
		}

		$days = Key_Expiry::days_left( $expires_at, $now );
		if ( $days < 1 ) {
			/* translators: %s: key expiry date in d.m.Y format. */
			return sprintf( __( 'Ключ перестанет действовать меньше чем через сутки (%s).', 'woodev-plugin-framework' ), $date ) . $tail;
		}

		/* translators: 1: key expiry date in d.m.Y format, 2: the days left, like «ещё 77 дней». */
		return sprintf( __( 'Ключ истекает %1$s (%2$s).', 'woodev-plugin-framework' ), $date, Russian_Plural::days_left( $days ) ) . $tail;
	}

	/**
	 * Reads stored health when the account store exposes it (`Wpdb_Account_Store` or a test double).
	 *
	 * @param int $account_id Account id.
	 * @return Health_Result|null
	 */
	private function read_health( int $account_id ): ?Health_Result {
		if ( $this->store instanceof Wpdb_Account_Store ) {
			return $this->store->health( $account_id );
		}

		if ( method_exists( $this->store, 'health' ) ) {
			$health = $this->store->health( $account_id );

			return $health instanceof Health_Result ? $health : null;
		}

		if ( method_exists( $this->store, 'health_of' ) ) {
			$health = $this->store->health_of( $account_id );

			return $health instanceof Health_Result ? $health : null;
		}

		return null;
	}

	/**
	 * Tells whether every required credential field of the adapter is non-empty.
	 *
	 * @param array<string,mixed> $credentials Account credentials map.
	 * @return bool
	 */
	private function has_all_credentials( array $credentials ): bool {
		$fields = $this->adapter->credential_fields();
		$names  = array_merge( [ $fields->identifier() ], $fields->secrets() );

		foreach ( $names as $field ) {
			if ( '' === trim( (string) ( $credentials[ $field ] ?? '' ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Builds the connected detail line. A stored OK detail (already redacted) is shown as it is; without one: currency, expiry date and switch state.
	 *
	 * @param Account                 $account    Account.
	 * @param \DateTimeImmutable|null $expires_at Expiry timestamp, or null.
	 * @param \DateTimeImmutable      $now        Current timestamp.
	 * @param string                  $stored     Redacted OK detail the adapter stored, or empty.
	 * @return string
	 */
	private function connected_detail( Account $account, ?\DateTimeImmutable $expires_at, \DateTimeImmutable $now, string $stored = '' ): string {
		if ( '' !== $stored ) {
			$text = preg_match( '/[.!?]$/u', $stored ) ? $stored : $stored . '.';

			return $account->is_enabled() ? $text : $text . ' ' . __( 'Аккаунт выключен.', 'woodev-plugin-framework' );
		}

		$parts = [ __( 'Подключено', 'woodev-plugin-framework' ) ];

		$currency = trim( (string) $account->setting( 'currency', '' ) );
		if ( '' !== $currency ) {
			/* translators: %s: ISO currency code of the seller cabinet. */
			$parts[] = sprintf( __( 'валюта %s', 'woodev-plugin-framework' ), $currency );
		}

		if ( null !== $expires_at ) {
			$date    = Date_Text::date( $expires_at->getTimestamp() );
			$days    = Key_Expiry::days_left( $expires_at, $now );
			$parts[] = sprintf(
				/* translators: 1: expiry date in d.m.Y format, 2: the days left, like «ещё 77 дней». */
				__( 'ключ до %1$s (%2$s)', 'woodev-plugin-framework' ),
				$date,
				Russian_Plural::days_left( $days )
			);
		}

		if ( ! $account->is_enabled() ) {
			$parts[] = __( 'аккаунт выключен', 'woodev-plugin-framework' );
		}

		return implode( ', ', $parts ) . '.';
	}

	/**
	 * Fallback localized error text when `Health_Result::message()` is empty.
	 *
	 * @param string $status      Non-OK status code.
	 * @param string $marketplace Marketplace display name.
	 * @return string
	 */
	private function fallback_error_detail( string $status, string $marketplace ): string {
		switch ( $status ) {
			case Health_Result::ROLE_MISSING:
				return __( 'У ключа недостаточно прав для работы с API.', 'woodev-plugin-framework' );
			case Health_Result::KEY_EXPIRED:
				return __( 'Срок действия ключа истёк.', 'woodev-plugin-framework' );
			case Health_Result::UNREACHABLE:
				/* translators: %s: marketplace name. */
				return sprintf( __( '%s сейчас не отвечает. Повторите проверку позже.', 'woodev-plugin-framework' ), $marketplace );
		}

		return __( 'Ключ отклонён маркетплейсом. Проверьте учётные данные.', 'woodev-plugin-framework' );
	}
}
