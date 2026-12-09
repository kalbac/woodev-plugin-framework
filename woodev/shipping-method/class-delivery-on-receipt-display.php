<?php
/**
 * «Доставка при получении» after the order exists: what the buyer and the merchant read, and the two order notes (#1475).
 *
 * @package Woodev\Framework\Shipping
 */

namespace Woodev\Framework\Shipping;

use Woodev\Framework\Shipping\Order\Delivery_Status;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( __NAMESPACE__ . '\Delivery_On_Receipt_Display' ) ) :

	/**
	 * The order-side views of «delivery paid on receipt» (spec 2026-12-09-1475 §6 rule 4 and §8).
	 *
	 * While the mode applies the delivery line costs 0 and the order total is the goods alone, so without this class
	 * nothing on the order says that a delivery price is still to be paid. It adds:
	 *
	 * - one row «Доставка (оплата при получении)» to every place WooCommerce prints the order's totals — the emails, the
	 *   thank-you page, «Мои заказы» ({@see self::add_totals_row()}) — and to the order editor
	 *   ({@see self::print_admin_row()});
	 * - one order note when the order is built, naming the amount and the refusal risk ({@see self::note_order_created()});
	 * - one order note when the parcel starts coming back ({@see self::note_return()}).
	 *
	 * Every amount is read through {@see Delivery_On_Receipt::due()}, the shipping lines' meta being the only authority.
	 * Each note is written once per order: a marker meta remembers it, so a checkout retry that rebuilds the same order,
	 * or a carrier that reports the return twice, does not repeat it.
	 *
	 * Static and fleet-wide, wired by {@see Delivery_On_Receipt::register()}.
	 *
	 * @since 2.1.54
	 */
	final class Delivery_On_Receipt_Display {

		/**
		 * Order meta: the amount the creation note was written for, so a retry of the same order is silent and an order
		 * re-priced to another amount is told once more.
		 */
		public const NOTED_META = '_woodev_delivery_on_receipt_noted';

		/**
		 * Order meta: the refusal note was written.
		 */
		public const RETURN_NOTED_META = '_woodev_delivery_on_receipt_return_noted';

		/**
		 * The key of the added row in the order's totals.
		 */
		public const ROW_KEY = 'woodev_delivery_on_receipt';

		/**
		 * @var bool whether the hooks are wired for this request
		 */
		private static bool $registered = false;

		/**
		 * Wires the hooks once per request.
		 *
		 * @since 2.1.54
		 *
		 * @return void
		 */
		public static function register(): void {

			if ( self::$registered ) {
				return;
			}

			self::$registered = true;

			add_filter( 'woocommerce_get_order_item_totals', [ self::class, 'add_totals_row' ], 10, 2 );
			add_action( 'woocommerce_admin_order_totals_after_shipping', [ self::class, 'print_admin_row' ] );

			// both run after the order is saved and after `Delivery_On_Receipt` has rebuilt its record
			add_action( 'woocommerce_checkout_order_created', [ self::class, 'note_order_created' ] );
			add_action( 'woocommerce_store_api_checkout_order_processed', [ self::class, 'note_order_created' ], 20 );
			add_action( 'woodev_shipping_delivery_status_changed', [ self::class, 'note_return' ], 10, 3 );
		}

		/**
		 * Forgets the per-request wiring. Tests only.
		 *
		 * @internal
		 *
		 * @since 2.1.54
		 *
		 * @return void
		 */
		public static function reset(): void {
			self::$registered = false;
		}

		/**
		 * Adds the row «Доставка (оплата при получении): 350 ₽» right after the delivery row.
		 *
		 * @internal Hooked on `woocommerce_get_order_item_totals`; not for direct calls.
		 *
		 * @since 2.1.54
		 *
		 * @param mixed $rows  the totals rows, keyed by row.
		 * @param mixed $order the order.
		 * @return mixed
		 */
		public static function add_totals_row( $rows, $order ) {

			if ( ! is_array( $rows ) || ! $order instanceof \WC_Order ) {
				return $rows;
			}

			$amount = Delivery_On_Receipt::due( $order )['amount'];

			if ( $amount <= 0 ) {
				return $rows;
			}

			$row = [
				self::ROW_KEY => [
					'label' => __( 'Доставка (оплата при получении):', 'woodev-plugin-framework' ),
					'value' => wc_price( $amount, [ 'currency' => $order->get_currency() ] ),
				],
			];

			// after the delivery row; without one (a custom row set) just before the total, so the sum stays last
			$anchor = array_key_exists( 'shipping', $rows ) ? 'shipping' : null;

			if ( null === $anchor ) {
				$at = array_search( 'order_total', array_keys( $rows ), true );

				return false === $at ? $rows + $row : array_slice( $rows, 0, $at, true ) + $row + array_slice( $rows, $at, null, true );
			}

			$at = array_search( $anchor, array_keys( $rows ), true );

			return array_slice( $rows, 0, $at + 1, true ) + $row + array_slice( $rows, $at + 1, null, true );
		}

		/**
		 * The same row under the delivery total of the order editor.
		 *
		 * @internal Hooked on `woocommerce_admin_order_totals_after_shipping`; not for direct calls.
		 *
		 * @since 2.1.54
		 *
		 * @param mixed $order_id the order id.
		 * @return void
		 */
		public static function print_admin_row( $order_id ): void {

			$order = wc_get_order( (int) $order_id );

			if ( ! $order instanceof \WC_Order ) {
				return;
			}

			$amount = Delivery_On_Receipt::due( $order )['amount'];

			if ( $amount <= 0 ) {
				return;
			}

			?>
			<tr class="woodev-delivery-on-receipt-total">
				<td class="label"><?php esc_html_e( 'Доставка (оплата при получении):', 'woodev-plugin-framework' ); ?></td>
				<td width="1%"></td>
				<td class="total"><?php echo wp_kses_post( wc_price( $amount, [ 'currency' => $order->get_currency() ] ) ); ?></td>
			</tr>
			<?php
		}

		/**
		 * The note on the order: the delivery price is the recipient's to pay, and is lost if the parcel is refused.
		 *
		 * @internal Hooked on `woocommerce_checkout_order_created` and `woocommerce_store_api_checkout_order_processed`.
		 *
		 * @since 2.1.54
		 *
		 * @param mixed $order the order that was just built.
		 * @return void
		 */
		public static function note_order_created( $order ): void {

			if ( ! $order instanceof \WC_Order ) {
				return;
			}

			$amount = Delivery_On_Receipt::due( $order )['amount'];

			if ( $amount <= 0 ) {
				return;
			}

			$noted = Order_Amount::normalize( $amount );

			if ( (string) $order->get_meta( self::NOTED_META ) === (string) $noted ) {
				return;
			}

			$order->update_meta_data( self::NOTED_META, (string) $noted );
			$order->save_meta_data();

			$order->add_order_note(
				sprintf(
					/* translators: %s: the delivery price, e.g. «350 ₽». */
					__( 'Доставка %s оплачивается покупателем при получении. Если покупатель откажется от посылки, эта сумма не будет получена.', 'woodev-plugin-framework' ),
					self::plain_amount( $amount, $order )
				)
			);
		}

		/**
		 * The note on the order when the parcel starts coming back: the delivery price was not collected. One note per
		 * order whatever the carrier reports afterwards; nothing is refunded, no status changes, no carrier is called.
		 *
		 * @internal Hooked on `woodev_shipping_delivery_status_changed`.
		 *
		 * @since 2.1.54
		 *
		 * @param mixed $order    the shipment's order.
		 * @param mixed $previous the previous canonical state.
		 * @param mixed $current  the current canonical state.
		 * @return void
		 */
		public static function note_return( $order, $previous, $current ): void {

			if ( ! $order instanceof \WC_Order || ! in_array( $current, [ Delivery_Status::RETURNING, Delivery_Status::RETURNED ], true ) ) {
				return;
			}

			$amount = Delivery_On_Receipt::due( $order )['amount'];

			if ( $amount <= 0 || '' !== (string) $order->get_meta( self::RETURN_NOTED_META ) ) {
				return;
			}

			$order->update_meta_data( self::RETURN_NOTED_META, '1' );
			$order->save_meta_data();

			$order->add_order_note(
				sprintf(
					/* translators: %s: the delivery price, e.g. «350 ₽». */
					__( 'Посылка возвращается: доставка %s с покупателя не получена.', 'woodev-plugin-framework' ),
					self::plain_amount( $amount, $order )
				)
			);
		}

		/**
		 * An amount as plain text for a note: the shop's currency format, no markup.
		 *
		 * @param float     $amount the amount.
		 * @param \WC_Order $order  the order, for its currency.
		 * @return string
		 */
		private static function plain_amount( float $amount, \WC_Order $order ): string {
			return trim( html_entity_decode( wp_strip_all_tags( wc_price( $amount, [ 'currency' => $order->get_currency() ] ) ), ENT_QUOTES, 'UTF-8' ) );
		}
	}

endif;
