<?php
/**
 * The «Pickup point» block of the WooCommerce order e-mails.
 *
 * @package Woodev\Framework\Shipping
 */

namespace Woodev\Framework\Shipping\Order;

defined( 'ABSPATH' ) || exit;

use Woodev\Framework\Shipping\Admin\Orders\Orders_Registry;

if ( ! class_exists( '\\Woodev\\Framework\\Shipping\\Order\\Buyer_Pickup_Point' ) ) :

	/**
	 * Names the chosen pickup point in every order e-mail (to the buyer and to the shop, HTML and plain), for every
	 * carrier plugin, whatever the order's address fields hold (#2230).
	 *
	 * WooCommerce fires `woocommerce_email_after_order_table` from the order-details part of its e-mails. One listener
	 * serves every active carrier: the carrier is resolved per order from its marker meta, and the point is the one
	 * stored under {@see \Woodev\Framework\Shipping\Admin\Orders\Orders_Provider::get_pickup_point_meta_key()}.
	 *
	 * **No point — no output.** Nothing is printed for a courier order, another carrier's order, or a stored value
	 * that holds no address.
	 *
	 * The markup lives in `templates/emails/pickup-point.php` and `templates/emails/plain/pickup-point.php`; a theme
	 * overrides them under `{theme}/woocommerce/woodev/shipping/emails/`.
	 *
	 * @since 2.1.41
	 */
	final class Buyer_Pickup_Point {
		/**
		 * @var self|null
		 */
		private static ?self $instance = null;

		/**
		 * Hooks the block once, however many carrier plugins ask for it.
		 *
		 * @since 2.1.41
		 *
		 * @return self
		 */
		public static function instance(): self {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}

			return self::$instance;
		}

		/**
		 * @since 2.1.41
		 */
		private function __construct() {
			add_action( 'woocommerce_email_after_order_table', [ $this, 'render' ], 10, 3 );
		}

		/**
		 * Prints the pickup point of an order into an e-mail, or nothing.
		 *
		 * @since 2.1.41
		 *
		 * @param \WC_Order|mixed $order         the order; WooCommerce occasionally hands over something else.
		 * @param bool            $sent_to_admin whether the e-mail goes to the shop.
		 * @param bool            $plain_text    whether the e-mail is plain text.
		 * @return void
		 */
		public function render( $order, $sent_to_admin = false, $plain_text = false ): void {
			if ( ! $order instanceof \WC_Order ) {
				return;
			}

			$provider = Orders_Registry::instance()->resolve_provider_for_order( $order );
			$key      = null !== $provider ? $provider->get_pickup_point_meta_key() : null;

			if ( null === $key ) {
				return;
			}

			// Read as stored, not rehydrated: Pickup_Point validates and throws, and an e-mail must not die on old data.
			$point   = \Woodev_Order_Compatibility::get_order_meta( $order, $key );
			$address = is_array( $point ) && is_scalar( $point['address'] ?? null ) ? trim( (string) $point['address'] ) : '';

			if ( '' === $address ) {
				return;
			}

			wc_get_template(
				$plain_text ? 'emails/plain/pickup-point.php' : 'emails/pickup-point.php',
				[
					'order'         => $order,
					'sent_to_admin' => (bool) $sent_to_admin,
					'point_name'    => is_scalar( $point['name'] ?? null ) ? trim( (string) $point['name'] ) : '',
					'point_address' => $address,
				],
				'woocommerce/woodev/shipping/',
				dirname( __DIR__ ) . '/templates/'
			);
		}
	}

endif;
