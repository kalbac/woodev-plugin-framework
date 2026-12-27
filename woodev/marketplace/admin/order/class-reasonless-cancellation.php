<?php
/**
 * Serializes a reasonless order cancellation until the marketplace outcome is known.
 *
 * @package Woodev\Framework\Marketplace\Admin\Order
 */

namespace Woodev\Framework\Marketplace\Admin\Order;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Data\Persistence_Exception;
use Woodev\Framework\Shipping\Order\Order_Lock;

defined( 'ABSPATH' ) || exit;

/**
 * Both order screens share a durable receipt written before delegating the cancellation.
 * The ordinary terminal check takes precedence once the canonical refresh closes the order.
 * The receipt also guards against a later stale open snapshot for the same posting.
 *
 * @internal
 * @since 2.1.71
 */
final class Reasonless_Cancellation {
	private const LOCK_SCOPE  = 'mp_cancel';
	private const META_PREFIX = '_woodev_mp_cancel_receipt_';
	private const RELEASED    = 'released:';

	/** @var array<string,true> Active named locks in this PHP request, including acquisition. */
	private static $active = [];

	/**
	 * Sends one cancellation for this order, account and posting until a refusal proves it can be retried.
	 *
	 * @since 2.1.71
	 *
	 * @param Reasonless_Canceller $canceller The adapter's cancellation.
	 * @param Account              $account   The authorised order account.
	 * @param \WC_Order            $order     The authorised order.
	 * @param string               $posting   The exact external posting identifier.
	 * @param int                  $reason_id The cancellation code (normally zero).
	 * @param string               $message   The cancellation message (normally empty).
	 * @return array{title:string}
	 * @throws Cancel_Refused When cancellation is already pending, unavailable or refused.
	 * @throws Persistence_Exception When the receipt cannot be read or saved reliably.
	 */
	public static function send( Reasonless_Canceller $canceller, Account $account, \WC_Order $order, string $posting, int $reason_id, string $message ): array {
		$order_id = $order->get_id();
		$lock     = Order_Lock::name( self::LOCK_SCOPE, $order_id );
		if ( isset( self::$active[ $lock ] ) ) {
			throw self::pending(); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		self::$active[ $lock ] = true;
		$owner                 = 0;
		try {
			$owner = Order_Lock::acquire_once( self::LOCK_SCOPE, $order_id );
			if ( 0 === $owner ) {
				throw self::pending(); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
			}

			$key   = self::META_PREFIX . hash( 'sha256', $account->adapter_id() . '|' . $account->id() . '|' . $posting );
			$token = self::claim( $canceller, $order, $posting, $key, $owner );
			try {
				return $canceller->cancel( $account, $posting, $reason_id, $message );
			} catch ( \Throwable $failure ) {
				if ( ! self::confirmed_refusal( $failure ) || ! self::forget( $order, $key, $token ) ) {
					self::refresh_uncertain( $canceller, $account, $posting );
				}
				throw $failure;
			}
		} finally {
			try {
				if ( $owner > 0 ) {
					Order_Lock::release( self::LOCK_SCOPE, $order_id, $owner );
				}
			} catch ( \Throwable $failure ) {
				self::report( 'Could not release the cancellation lock for order ' . $order_id );
			} finally {
				unset( self::$active[ $lock ] );
			}
		}
	}

	/**
	 * Records the attempt through WooCommerce's order data store before any remote call.
	 *
	 * @param Reasonless_Canceller $canceller The adapter's cancellation.
	 * @param \WC_Order            $order     The order.
	 * @param string               $posting   The exact external posting identifier.
	 * @param string               $key       The receipt meta key.
	 * @param int                  $owner     The connection that took the lock.
	 * @return string The token of the persisted attempt.
	 */
	private static function claim( Reasonless_Canceller $canceller, \WC_Order $order, string $posting, string $key, int $owner ): string {
		$receipts = self::receipts( $order, $key );
		if ( $posting !== $canceller->posting_number( $order ) || $canceller->is_finished( $order ) ) {
			throw new Cancel_Refused( __( 'Не удалось выполнить запрос. Обновите страницу и повторите.', 'woodev-plugin-framework' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}
		if ( [] !== $receipts ) {
			throw self::pending(); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		$token = bin2hex( random_bytes( 16 ) );
		try {
			// Append, so a reconnect cannot replace another connection's attempt.
			$order->add_meta_data( $key, $token );
			$order->save_meta_data();
			if ( [ $token ] === self::receipts( $order, $key ) && Order_Lock::is_held( self::LOCK_SCOPE, $order->get_id(), $owner ) ) {
				return $token;
			}
			throw Persistence_Exception::database( 'the order cancellation receipt under its lock' );
		} catch ( \Throwable $failure ) {
			self::forget( $order, $key, $token );
			throw $failure;
		}
	}

	/**
	 * Reads active attempt tokens and leaves the order's meta snapshot current.
	 *
	 * @param \WC_Order $order The order.
	 * @param string    $key   The receipt meta key.
	 * @return string[]
	 */
	private static function receipts( \WC_Order $order, string $key ): array {
		global $wpdb;

		$order->read_meta_data( true );
		if ( '' !== $wpdb->last_error ) {
			throw Persistence_Exception::read( 'the order cancellation receipt', $wpdb->last_error );
		}

		$values = array_column( $order->get_meta( $key, false, 'edit' ), 'value' );
		return array_values(
			array_filter(
				$values,
				static fn( string $value ): bool => 0 !== strpos( $value, self::RELEASED ) && ! in_array( self::RELEASED . $value, $values, true )
			)
		);
	}

	/**
	 * Releases just this proven unsent or definitively refused attempt.
	 *
	 * @param \WC_Order $order The order.
	 * @param string    $key   The receipt meta key.
	 * @param string    $token The attempt that may be released.
	 * @return bool Whether that attempt is clear.
	 */
	private static function forget( \WC_Order $order, string $key, string $token ): bool {
		try {
			if ( ! in_array( $token, self::receipts( $order, $key ), true ) ) {
				return true;
			}
			$order->delete_meta_data_value( $key, $token );
			$order->save_meta_data();
			if ( ! in_array( $token, self::receipts( $order, $key ), true ) ) {
				return true;
			}
		} catch ( \Throwable $failure ) {
			// Try recording the same evidence separately when WooCommerce cannot delete a meta row.
		}

		try {
			self::receipts( $order, $key );
			$order->add_meta_data( $key, self::RELEASED . $token );
			$order->save_meta_data();
			if ( ! in_array( $token, self::receipts( $order, $key ), true ) ) {
				return true;
			}
		} catch ( \Throwable $failure ) {
			// Preserve the original outcome and leave an actionable diagnostic below.
		}

		self::report( 'Could not clear proven unsent or refused cancellation receipt for order ' . $order->get_id() . ' (' . $key . ', ' . $token . ')' );
		return false;
	}

	/**
	 * Records local cleanup failures without replacing the outcome of the send.
	 *
	 * @param string $message Diagnostic with local order and attempt ids.
	 * @return void
	 */
	private static function report( string $message ): void {
		try {
			error_log( '[woodev] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Keep cleanup failures visible to support.
		} catch ( \Throwable $ignored ) {
			return;
		}
	}

	/**
	 * A reasonless adapter uses a 4xx refusal for a write it knows did not happen.
	 * A request timeout, a 5xx or any unclassified throwable leaves the remote outcome unknown.
	 *
	 * @param \Throwable $failure The adapter's failure.
	 * @return bool
	 */
	private static function confirmed_refusal( \Throwable $failure ): bool {
		if ( ! $failure instanceof Cancel_Refused ) {
			return false;
		}
		$status = $failure->status();

		return $status >= 400 && $status < 500 && 408 !== $status;
	}

	/**
	 * Uses the existing refresh after an uncertain write, preserving the original failure if queuing fails.
	 *
	 * @param Reasonless_Canceller $canceller The adapter's cancellation.
	 * @param Account              $account   The order account.
	 * @param string               $posting   The exact external posting identifier.
	 * @return void
	 */
	private static function refresh_uncertain( Reasonless_Canceller $canceller, Account $account, string $posting ): void {
		try {
			$canceller->queue_refresh( $account, $posting );
		} catch ( \Throwable $ignored ) {
			return; // A failed refresh cannot establish the cancellation's outcome either.
		}
	}

	/**
	 * @return Cancel_Refused The merchant-facing answer when an earlier attempt still holds the order.
	 */
	private static function pending(): Cancel_Refused {
		return new Cancel_Refused( __( 'Результат отмены ещё не подтверждён. Дождитесь обновления заказа.', 'woodev-plugin-framework' ) );
	}
}
