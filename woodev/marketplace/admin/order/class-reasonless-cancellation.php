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
		if ( ! Order_Lock::acquire( self::LOCK_SCOPE, $order_id, 0 ) ) {
			throw self::pending(); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		try {
			$key = self::claim( $canceller, $account, $order, $posting );
			try {
				return $canceller->cancel( $account, $posting, $reason_id, $message );
			} catch ( \Throwable $failure ) {
				if ( self::confirmed_refusal( $failure ) ) {
					$order->delete_meta_data( $key );
					$order->save_meta_data();
				} else {
					self::refresh_uncertain( $canceller, $account, $posting );
				}
				throw $failure;
			}
		} finally {
			Order_Lock::release( self::LOCK_SCOPE, $order_id );
		}
	}

	/**
	 * Records the attempt through WooCommerce's order data store before any remote call.
	 *
	 * @param Reasonless_Canceller $canceller The adapter's cancellation.
	 * @param Account              $account   The order account.
	 * @param \WC_Order            $order     The order.
	 * @param string               $posting   The exact external posting identifier.
	 * @return string The receipt's meta key.
	 */
	private static function claim( Reasonless_Canceller $canceller, Account $account, \WC_Order $order, string $posting ): string {
		global $wpdb;

		$order->read_meta_data( true );
		if ( '' !== $wpdb->last_error ) {
			throw Persistence_Exception::read( 'the order cancellation receipt', $wpdb->last_error );
		}
		if ( $posting !== $canceller->posting_number( $order ) || $canceller->is_finished( $order ) ) {
			throw new Cancel_Refused( __( 'Не удалось выполнить запрос. Обновите страницу и повторите.', 'woodev-plugin-framework' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		$key = self::META_PREFIX . hash( 'sha256', $account->adapter_id() . '|' . $account->id() . '|' . $posting );
		if ( '' !== $order->get_meta( $key, true, 'edit' ) ) {
			throw self::pending(); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		$order->update_meta_data( $key, '1' );
		$order->save_meta_data();
		$order->read_meta_data( true );
		if ( '' !== $wpdb->last_error || '1' !== $order->get_meta( $key, true, 'edit' ) || ! Order_Lock::is_held( self::LOCK_SCOPE, $order->get_id() ) ) {
			throw Persistence_Exception::database( 'the order cancellation receipt under its lock' );
		}

		return $key;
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
