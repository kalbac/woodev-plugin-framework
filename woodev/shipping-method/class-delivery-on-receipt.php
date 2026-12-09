<?php
/**
 * «Доставка при получении» — the buyer pays online for the goods, the carrier collects the delivery price (#1475).
 *
 * @package Woodev\Framework\Shipping
 */

namespace Woodev\Framework\Shipping;

use Woodev\Framework\Shipping\Order\Order_Currency;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( __NAMESPACE__ . '\Delivery_On_Receipt' ) ) :

	/**
	 * The shared core of «delivery paid on receipt».
	 *
	 * A payment gateway of ours carries a switch; a carrier's method class declares that it can collect a
	 * delivery-only payment from the recipient. While both hold for a package, the rate costs 0 — so the order total
	 * is exactly the money charged online — and the real amount rides on the rate's meta, which WooCommerce copies
	 * onto the order's shipping line. **That shipping line meta is the only authority for the amount**: export, guards
	 * and buyer texts read it through {@see self::due()}.
	 *
	 * The class owns four things:
	 *
	 * 1. **The decision** for one package, {@see self::applies()}.
	 * 2. **The cache identity.** WooCommerce serves a package's rates from the session while the package hash is
	 *    unchanged, without running `woocommerce_package_rates`. So the switch state of the chosen gateway rides on
	 *    the package ({@see self::PACKAGE_KEY}): a merchant who switches the option off changes the hash, and the
	 *    buyer's zero-cost rate is recalculated instead of being served again.
	 * 3. **The rate rewrite**, late on `woocommerce_package_rates`.
	 * 4. **The order record**: on every order build the derived order meta is recomputed from the shipping lines, and
	 *    an order whose line was priced for another gateway than the one it is paid by is stopped.
	 *
	 * «Which gateways have the switch on» is a registry option kept in step with the gateways' settings options, as
	 * {@see Fee_Payments} does for its instances: a shop where no gateway uses the mode never builds the payment
	 * gateways while a cart is being calculated, and keeps the payment plumbing off.
	 *
	 * Static and fleet-wide: every shipping plugin and every payment plugin calls {@see self::register()}, the first
	 * call wires the hooks. The class-map autoloader loads it for either kind of plugin, and it touches no shipping
	 * method until a carrier has declared the capability.
	 *
	 * @since 2.1.54
	 */
	final class Delivery_On_Receipt {

		/**
		 * Shipping line meta: what the recipient pays, tax included — a decimal string in the order currency.
		 */
		public const META_AMOUNT = '_woodev_delivery_on_receipt_amount';

		/**
		 * Shipping line meta: the tax part of the amount, a decimal string (`0` without tax).
		 */
		public const META_TAX = '_woodev_delivery_on_receipt_tax';

		/**
		 * Shipping line meta: the id of the payment gateway the mode was applied for.
		 */
		public const META_GATEWAY = '_woodev_delivery_on_receipt_gateway';

		/**
		 * Order meta: the sum over the shipping lines. Derived, for list queries only — never read it for money.
		 */
		public const ORDER_META_TOTAL = '_woodev_delivery_on_receipt_total';

		/**
		 * The package key the chosen gateway's switch state travels under: `1` or `0`.
		 */
		public const PACKAGE_KEY = 'woodev_delivery_on_receipt';

		/**
		 * The gateway setting that holds the switch.
		 */
		public const OPTION_ENABLED = 'delivery_on_receipt';

		/**
		 * The gateway setting that holds the merchant's notice text for the buyer.
		 */
		public const OPTION_NOTICE = 'delivery_on_receipt_notice';

		/**
		 * The registry: ids of the gateways whose saved settings have the switch on.
		 */
		public const REGISTRY_OPTION = 'woodev_delivery_on_receipt_gateways';

		/**
		 * The placeholder of the buyer notice that stands for the delivery price.
		 */
		public const PLACEHOLDER = '{сумма доставки}';

		/**
		 * After any third-party price filter: what is moved to the meta is the price the buyer was shown.
		 */
		private const RATES_PRIORITY = 100000;

		/**
		 * The error code of an order stopped because its delivery was priced for another payment method.
		 */
		private const ERROR_CODE = 'woodev_delivery_on_receipt_gateway_changed';

		/**
		 * @var bool whether this request already wired the hooks
		 */
		private static bool $registered = false;

		/**
		 * @var bool whether a registered method class declared the capability
		 */
		private static bool $has_carrier = false;

		/**
		 * @var object|null a stand-in for `WC()`. Tests only: `WC` is never defined in the unit-test process.
		 */
		private static ?object $runtime = null;

		/**
		 * @var callable|null answers {@see self::order_to_pay()}. Tests only: defining `is_wc_endpoint_url()` in a unit test
		 *                    would change every later `function_exists()` test in the process.
		 */
		private static $order_to_pay_for_tests = null;

		/**
		 * Wires the hooks once per request; later plugins are no-ops.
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

			add_action( 'added_option', [ self::class, 'on_option_added' ], 10, 2 );
			add_action( 'updated_option', [ self::class, 'on_option_updated' ], 10, 3 );
			add_action( 'deleted_option', [ self::class, 'on_option_deleted' ] );

			add_filter( 'woocommerce_cart_shipping_packages', [ self::class, 'add_switch_state_to_packages' ] );
			add_filter( 'woocommerce_package_rates', [ self::class, 'move_cost_to_rate_meta' ], self::RATES_PRIORITY, 2 );
			add_filter( 'woocommerce_cart_shipping_method_full_label', [ self::class, 'add_amount_to_rate_label' ], 10, 2 );

			// before the order is saved: the classic `woocommerce_checkout_order_processed` runs after the save
			add_action( 'woocommerce_checkout_create_order', [ self::class, 'on_checkout_create_order' ] );
			add_action( 'woocommerce_store_api_checkout_order_processed', [ self::class, 'on_store_api_order_processed' ] );

			// what the buyer and the merchant read once the order exists
			Delivery_On_Receipt_Display::register();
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
			self::$registered  = false;
			self::$has_carrier = false;
			self::$runtime     = null;

			Delivery_On_Receipt_Display::reset();

			self::$order_to_pay_for_tests = null;
		}

		/**
		 * Answers the pay-for-order page's order from `$resolver` instead of the page. Tests only.
		 *
		 * @internal
		 *
		 * @since 2.1.54
		 *
		 * @param callable|null $resolver `fn(): ?\WC_Order`, or `null` to read the page again.
		 * @return void
		 */
		public static function use_order_to_pay_for_tests( ?callable $resolver ): void {
			self::$order_to_pay_for_tests = $resolver;
		}

		/**
		 * Answers `WC()` from `$runtime` instead. Tests only.
		 *
		 * @internal
		 *
		 * @since 2.1.54
		 *
		 * @param object|null $runtime the stand-in, or `null` to read WooCommerce again.
		 * @return void
		 */
		public static function use_runtime_for_tests( ?object $runtime ): void {
			self::$runtime = $runtime;
		}

		/**
		 * Notes that a delivery which can collect its price on receipt exists, when one of the classes declares it
		 * ({@see Shipping_Method::declares_delivery_on_receipt()}).
		 *
		 * Called by each shipping plugin once, with its method classes. A request flag, never an option: the
		 * declaration is code, so it cannot go stale when the carrier plugin is deactivated.
		 *
		 * @since 2.1.54
		 *
		 * @param string[] $method_classes the plugin's shipping method classes.
		 * @return void
		 */
		public static function declare_carriers( array $method_classes ): void {

			foreach ( $method_classes as $class ) {
				if ( is_string( $class ) && is_subclass_of( $class, Shipping_Method::class ) && $class::declares_delivery_on_receipt() ) {
					self::$has_carrier = true;

					return;
				}
			}
		}

		/**
		 * Whether a delivery that can collect its price on receipt exists on this site.
		 *
		 * @since 2.1.54
		 *
		 * @return bool
		 */
		public static function has_carrier(): bool {
			return self::$has_carrier;
		}

		/**
		 * Whether the mode can arise at all: a capable carrier exists and some gateway has the switch saved on.
		 *
		 * The reason {@see Fee_Payments::is_used()} turns the payment plumbing on for the mode.
		 *
		 * @since 2.1.54
		 *
		 * @return bool
		 */
		public static function is_used(): bool {
			return self::$has_carrier && [] !== self::registry();
		}

		/**
		 * Whether the gateway is one of ours, supports the feature and has the switch on.
		 *
		 * @since 2.1.54
		 *
		 * @param string $gateway_id payment gateway id.
		 * @return bool
		 */
		public static function is_gateway_enabled( string $gateway_id ): bool {

			// the registry answers for every other gateway without building the payment gateways
			if ( '' === $gateway_id || ! isset( self::registry()[ $gateway_id ] ) ) {
				return false;
			}

			$gateway = self::gateway( $gateway_id );

			// `instanceof` first: it does not load the payment module on a site that has only a carrier plugin
			return $gateway instanceof \Woodev_Payment_Gateway
				&& $gateway->supports( \Woodev_Payment_Gateway::FEATURE_DELIVERY_ON_RECEIPT )
				&& 'yes' === $gateway->get_option( self::OPTION_ENABLED, 'no' );
		}

		/**
		 * The text a gateway shows the buyer unless the merchant wrote their own. `{сумма доставки}` is replaced by
		 * the delivery price.
		 *
		 * @since 2.1.54
		 *
		 * @return string
		 */
		public static function default_notice(): string {
			return __( 'Сейчас вы оплачиваете заказ без учёта доставки. При получении нужно будет оплатить {сумма доставки}.', 'woodev-plugin-framework' );
		}

		/**
		 * The whole decision for one package: whether this method's rate is paid on receipt.
		 *
		 * True only when the package's payment method has the switch on, the buyer pays in the shop currency, the
		 * cart's goods cost something (with free goods there is no payment step, and the session only remembers an
		 * old gateway) and the method can collect for this package.
		 *
		 * @since 2.1.54
		 *
		 * @param Shipping_Method $method  the shipping method.
		 * @param array           $package WooCommerce shipping package.
		 * @return bool
		 */
		public static function applies( Shipping_Method $method, array $package ): bool {
			return self::is_open_for_package( $package ) && $method->can_collect_delivery_on_receipt( $package );
		}

		/**
		 * What the recipient pays the carrier for this order, summed from the shipping lines' meta.
		 *
		 * The export contract of a carrier plugin: an amount above 0 means the goods are prepaid and the recipient
		 * pays exactly that amount.
		 *
		 * @since 2.1.54
		 *
		 * @param \WC_Order $order the order.
		 * @return array{amount: float, tax: float, lines: array<int, array{line: \WC_Order_Item_Shipping, amount: float, tax: float, gateway: string}>}
		 *               `amount` includes `tax`; all zero and no lines when no shipping line carries the amount.
		 */
		public static function due( \WC_Order $order ): array {

			$due = [
				'amount' => 0.0,
				'tax'    => 0.0,
				'lines'  => [],
			];

			foreach ( $order->get_shipping_methods() as $line ) {

				$amount = $line->get_meta( self::META_AMOUNT );

				if ( ! is_numeric( $amount ) || (float) $amount <= 0 ) {
					continue;
				}

				$tax = $line->get_meta( self::META_TAX );
				$tax = is_numeric( $tax ) ? (float) $tax : 0.0;

				$due['amount'] += (float) $amount;
				$due['tax']    += $tax;
				$due['lines'][] = [
					'line'    => $line,
					'amount'  => (float) $amount,
					'tax'     => $tax,
					'gateway' => (string) $line->get_meta( self::META_GATEWAY ),
				];
			}

			$due['amount'] = Order_Amount::normalize( $due['amount'] );
			$due['tax']    = Order_Amount::normalize( $due['tax'] );

			return $due;
		}

		/**
		 * Why an order edit would lose the amount its delivery is paid with on receipt, or `null` when it would not.
		 *
		 * The admin order editor asks it before it writes anything. The amount is lost when the edited order keeps
		 * the same rate at a price of 0 (what the editor shows for such a line) but its payment method no longer
		 * has the mode on: nothing would then collect the delivery — neither the order total nor the carrier.
		 *
		 * @since 2.1.55
		 *
		 * @param \WC_Order            $order          the order, before the edit.
		 * @param array<string, mixed> $line           the validated shipping line the edit writes.
		 * @param string               $payment_method the payment method the edit gives the order.
		 * @return string|null a sentence for the manager.
		 */
		public static function edit_refusal( \WC_Order $order, array $line, string $payment_method ): ?string {
			return self::refusal_for( self::kept_line( self::due( $order )['lines'], $line ), $payment_method );
		}

		/**
		 * Brings the shipping line the admin order editor wrote for an order in step with the rule the checkout applies,
		 * and the order record with it. The line must already be on the order, its payment method and goods set.
		 *
		 * The amount on the line's meta is never taken from the editor's request: it is decided here.
		 *
		 * - the rule applies to the order (the payment method has the mode on, the order is in the shop currency, it has
		 *   goods and the carrier can collect for its destination) and the line has a price → the price is moved to the
		 *   meta and the line costs 0, as {@see self::move_cost_to_rate_meta()} does for a rate;
		 * - the same rate at a price of 0, as the editor shows a line that was paid on receipt → the amount it held stays;
		 * - otherwise the line carries no amount.
		 *
		 * A new price carries the shipping tax WooCommerce would calculate for the line (the order's tax location,
		 * exemption and shipping tax class): the amount is the price plus that tax, the tax part is that tax.
		 *
		 * @since 2.1.55
		 *
		 * @param \WC_Order               $order   the order.
		 * @param \WC_Order_Item_Shipping $item    the line the editor wrote.
		 * @param array                   $before  the {@see self::due()} `lines` of the order before the edit.
		 * @param array                   $package the package the carrier is asked about: the order's destination and its
		 *                                         lines that need shipping, as the checkout builds it.
		 * @return void
		 *
		 * @throws \DomainException when the edit would lose the amount ({@see self::edit_refusal()}) or the tax of the new
		 *                          price cannot be calculated, whoever calls.
		 */
		public static function apply_to_edited_line( \WC_Order $order, \WC_Order_Item_Shipping $item, array $before, array $package ): void {

			$payment = (string) $order->get_payment_method();
			$price   = (float) $item->get_total();
			$kept    = self::kept_line(
				$before,
				[
					'method_id'   => $item->get_method_id(),
					'instance_id' => $item->get_instance_id(),
					'cost'        => $price,
				]
			);
			$refusal = self::refusal_for( $kept, $payment );

			if ( null !== $refusal ) {
				throw new \DomainException( $refusal ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a sentence for the manager, escaped where it is shown.
			}

			// what the request carried is never trusted: the amount is decided here
			foreach ( [ self::META_AMOUNT, self::META_TAX, self::META_GATEWAY ] as $key ) {
				$item->delete_meta_data( $key );
			}

			if ( null !== $kept ) {
				self::put_amount( $item, $kept['amount'], $kept['tax'], $payment );
			} elseif ( $price > 0 && self::is_open_for_order( $order, $item, $package ) ) {
				$tax = self::shipping_tax( $order, $item );

				self::put_amount( $item, $price + $tax, $tax, $payment );
				$item->set_total( '0' );
				$item->set_taxes( [] );
			}

			self::sync_order( $order );
		}

		/**
		 * What the buyer will pay the carrier on receipt for the cart as it stands: the amount the chosen rate of each
		 * package carries on its meta ({@see self::move_cost_to_rate_meta()}). Not an order — the checkout page and the
		 * pickup point check read it before any order exists.
		 *
		 * @since 2.1.54
		 *
		 * @param string $gateway_id only the rates priced for this payment method; `''` for any.
		 * @return float `0` while no chosen rate carries an amount.
		 */
		public static function cart_amount( string $gateway_id = '' ): float {

			$woo      = self::wc();
			$shipping = null !== $woo && is_callable( [ $woo, 'shipping' ] ) ? $woo->shipping() : null;
			$packages = is_object( $shipping ) ? (array) $shipping->get_packages() : [];
			$session  = self::session();
			$chosen   = null === $session ? [] : $session->get( 'chosen_shipping_methods' );
			$chosen   = is_array( $chosen ) ? $chosen : [];
			$sum      = 0.0;

			// a REST call (the pickup point list) has no calculated packages: the rates WooCommerce keeps in the session answer
			if ( [] === $packages ) {
				foreach ( array_keys( $chosen ) as $key ) {
					$cached = null === $session ? null : $session->get( 'shipping_for_package_' . $key );

					if ( is_array( $cached ) && isset( $cached['rates'] ) ) {
						$packages[ $key ] = [ 'rates' => $cached['rates'] ];
					}
				}
			}

			foreach ( $packages as $key => $package ) {

				$rate_id = $chosen[ $key ] ?? '';
				$rate    = is_array( $package ) && is_string( $rate_id ) ? ( $package['rates'][ $rate_id ] ?? null ) : null;

				if ( ! $rate instanceof \WC_Shipping_Rate ) {
					continue;
				}

				$meta = (array) $rate->get_meta_data();

				if ( '' !== $gateway_id && ( $meta[ self::META_GATEWAY ] ?? '' ) !== $gateway_id ) {
					continue;
				}

				$amount = $meta[ self::META_AMOUNT ] ?? '';

				if ( is_numeric( $amount ) && (float) $amount > 0 ) {
					$sum += (float) $amount;
				}
			}

			return Order_Amount::normalize( $sum );
		}

		/**
		 * Whether the delivery the buyer has chosen is paid on receipt with this payment method: a chosen rate was
		 * priced for it. The pickup point check asks it, so a point without cash is refused only when there is money to
		 * collect — a free delivery or a delivery the carrier cannot collect leaves every point open.
		 *
		 * @since 2.1.54
		 *
		 * @param string $payment_method the payment method id.
		 * @return bool
		 */
		public static function applies_to_chosen_rates( string $payment_method ): bool {
			return '' !== $payment_method && self::$has_carrier && self::cart_amount( $payment_method ) > 0;
		}

		/**
		 * The notice a gateway shows above its own box, or `''` when the mode does not apply here.
		 *
		 * The saved text (the default when empty) with `{сумма доставки}` replaced by the formatted amount. On the
		 * checkout the amount is the chosen rates' sum for this gateway; on the pay-for-order page there is no cart,
		 * so it is the order's own {@see self::due()}.
		 *
		 * @since 2.1.54
		 *
		 * @param string $gateway_id the payment gateway id.
		 * @return string HTML, safe to print.
		 */
		public static function notice_html( string $gateway_id ): string {

			if ( ! self::$has_carrier || ! self::is_gateway_enabled( $gateway_id ) ) {
				return '';
			}

			$order  = self::order_to_pay();
			$amount = null === $order ? self::cart_amount( $gateway_id ) : self::due( $order )['amount'];

			if ( $amount <= 0 ) {
				return '';
			}

			$gateway = self::gateway( $gateway_id );
			$text    = $gateway instanceof \WC_Payment_Gateway ? trim( (string) $gateway->get_option( self::OPTION_NOTICE, '' ) ) : '';
			$text    = '' === $text ? self::default_notice() : $text;

			return str_replace( self::PLACEHOLDER, wc_price( $amount ), esc_html( $text ) );
		}

		/**
		 * The delivery row of the cart and the checkout: «СДЭК — до пункта выдачи: 350 ₽ при получении».
		 *
		 * WooCommerce prints no price for a rate that costs 0, so the amount the rate carries on its meta is added.
		 *
		 * @internal Hooked on `woocommerce_cart_shipping_method_full_label`; not for direct calls.
		 *
		 * @since 2.1.54
		 *
		 * @param mixed $label the label WooCommerce built.
		 * @param mixed $rate  the shipping rate.
		 * @return mixed
		 */
		public static function add_amount_to_rate_label( $label, $rate ) {

			if ( ! is_string( $label ) || ! $rate instanceof \WC_Shipping_Rate ) {
				return $label;
			}

			$amount = ( (array) $rate->get_meta_data() )[ self::META_AMOUNT ] ?? '';

			if ( ! is_numeric( $amount ) || (float) $amount <= 0 ) {
				return $label;
			}

			return sprintf(
				/* translators: 1: delivery method name, 2: the price of the delivery, paid on receipt */
				__( '%1$s: %2$s при получении', 'woodev-plugin-framework' ),
				$label,
				wc_price( (float) $amount )
			);
		}

		/**
		 * The pay-for-order page: WooCommerce does not calculate shipping there, so an order whose delivery is to be
		 * collected on receipt may be paid only by a gateway that has the switch on. Otherwise a switch to cash on
		 * delivery would collect the goods with the delivery gone.
		 *
		 * @internal Called by {@see Checkout\Checkout_Handler::apply_gateway_coordination()}; not for direct calls.
		 *
		 * @since 2.1.54
		 *
		 * @param array<string, mixed> $gateways the available gateways, by id.
		 * @return array<string, mixed>
		 */
		public static function narrow_gateways_for_order_to_pay( array $gateways ): array {

			// a shop with no capable carrier keeps its pay-for-order page as it was
			$order = self::$has_carrier ? self::order_to_pay() : null;

			if ( null === $order || self::due( $order )['amount'] <= 0 ) {
				return $gateways;
			}

			return array_filter(
				$gateways,
				static fn( $gateway_id ): bool => self::is_gateway_enabled( (string) $gateway_id ),
				ARRAY_FILTER_USE_KEY
			);
		}

		/**
		 * Adds the chosen gateway's switch state to every shipping package, so a switch flipped by the merchant is a
		 * new package hash. Nothing is added while no capable carrier exists or no payment method is chosen.
		 *
		 * @internal Hooked on `woocommerce_cart_shipping_packages`; not for direct calls.
		 *
		 * @since 2.1.54
		 *
		 * @param mixed $packages the cart's shipping packages.
		 * @return mixed
		 */
		public static function add_switch_state_to_packages( $packages ) {

			if ( ! is_array( $packages ) || [] === $packages || ! self::$has_carrier ) {
				return $packages;
			}

			$chosen = self::session_payment_method();

			if ( '' === $chosen ) {
				return $packages;
			}

			$state = self::is_gateway_enabled( $chosen ) ? '1' : '0';

			foreach ( $packages as $key => $package ) {
				if ( is_array( $package ) ) {
					$packages[ $key ][ self::PACKAGE_KEY ] = $state;
				}
			}

			return $packages;
		}

		/**
		 * Moves the price of every rate the mode applies to into the rate's meta and leaves the rate at 0.
		 *
		 * A rate that already costs nothing (free delivery by threshold or coupon) is left alone: there is nothing
		 * to collect. The label is not changed, so the order keeps a clean method name.
		 *
		 * @internal Hooked late on `woocommerce_package_rates`; not for direct calls.
		 *
		 * @since 2.1.54
		 *
		 * @param mixed $rates   the package's rates.
		 * @param mixed $package WooCommerce shipping package.
		 * @return mixed
		 */
		public static function move_cost_to_rate_meta( $rates, $package ) {

			if ( ! is_array( $rates ) || ! is_array( $package ) || ! self::$has_carrier || ! self::is_open_for_package( $package ) ) {
				return $rates;
			}

			$gateway_id = self::payment_method( $package );

			foreach ( $rates as $rate ) {

				if ( ! $rate instanceof \WC_Shipping_Rate ) {
					continue;
				}

				$tax    = (float) array_sum( array_map( 'floatval', (array) $rate->get_taxes() ) );
				$amount = (float) $rate->get_cost() + $tax;

				if ( $amount <= 0 ) {
					continue;
				}

				$method = Order_Currency::rate_method( $rate->get_method_id() . ':' . $rate->get_instance_id() );

				if ( null === $method || ! $method->can_collect_delivery_on_receipt( $package ) ) {
					continue;
				}

				// scalars: the Store API publishes rate meta as strings
				$rate->add_meta_data( self::META_AMOUNT, self::decimal( $amount ) );
				$rate->add_meta_data( self::META_TAX, self::decimal( $tax ) );
				$rate->add_meta_data( self::META_GATEWAY, $gateway_id );

				$rate->set_cost( 0 );
				$rate->set_taxes( [] );
			}

			return $rates;
		}

		/**
		 * Classic checkout: brings the order record in step with its shipping lines before the order is saved.
		 *
		 * @internal Hooked on `woocommerce_checkout_create_order`; not for direct calls.
		 *
		 * @since 2.1.54
		 *
		 * @param mixed $order the order being built.
		 * @return void
		 *
		 * @throws \Exception when a shipping line was priced for another payment method than the order's.
		 */
		public static function on_checkout_create_order( $order ): void {

			if ( $order instanceof \WC_Order ) {
				self::sync_order( $order );
			}
		}

		/**
		 * Block checkout: the same, after WooCommerce has rebuilt the draft order from the cart.
		 *
		 * @internal Hooked on `woocommerce_store_api_checkout_order_processed`; not for direct calls.
		 *
		 * @since 2.1.54
		 *
		 * @param mixed $order the order.
		 * @return void
		 *
		 * @throws \Exception the Store API's `RouteException` when a shipping line was priced for another payment
		 *                    method than the order's.
		 */
		public static function on_store_api_order_processed( $order ): void {

			// the order is already stored here, so a changed record has to be saved
			if ( $order instanceof \WC_Order && self::sync_order( $order ) ) {
				$order->save();
			}
		}

		/**
		 * `added_option` — a gateway's settings may arrive with the switch on.
		 *
		 * @internal
		 *
		 * @since 2.1.54
		 *
		 * @param mixed $option the option name.
		 * @param mixed $value  the option value.
		 * @return void
		 */
		public static function on_option_added( $option, $value ): void {
			self::track( $option, $value );
		}

		/**
		 * `updated_option` — a gateway's settings may have gained or lost the switch.
		 *
		 * @internal
		 *
		 * @since 2.1.54
		 *
		 * @param mixed $option the option name.
		 * @param mixed $old    the previous value.
		 * @param mixed $value  the new value.
		 * @return void
		 */
		public static function on_option_updated( $option, $old, $value ): void {
			self::track( $option, $value );
		}

		/**
		 * `deleted_option` — a gateway's settings are gone, and its switch with them.
		 *
		 * @internal
		 *
		 * @since 2.1.54
		 *
		 * @param mixed $option the option name.
		 * @return void
		 */
		public static function on_option_deleted( $option ): void {
			self::track( $option, null );
		}

		/**
		 * Conditions of {@see self::applies()} that do not depend on the method: the gateway, the currency, the goods.
		 *
		 * @param array $package WooCommerce shipping package.
		 * @return bool
		 */
		private static function is_open_for_package( array $package ): bool {
			return self::is_gateway_enabled( self::payment_method( $package ) )
				&& ! self::is_buyer_currency_foreign()
				&& self::goods_total() > 0;
		}

		/**
		 * The payment method a package is calculated for: the one on the package
		 * ({@see Fee_Payments::add_chosen_payment_to_packages()}), else the session's — the source
		 * `Shipping_Method::payment_method_for_package()` uses.
		 *
		 * @param array $package WooCommerce shipping package.
		 * @return string `''` when none is chosen yet.
		 */
		private static function payment_method( array $package ): string {

			$on_package = $package[ Fee_Payments::PACKAGE_KEY ] ?? '';

			return is_string( $on_package ) && '' !== $on_package ? $on_package : self::session_payment_method();
		}

		/**
		 * Payment on receipt is not offered for a framework delivery in a foreign currency
		 * ({@see Checkout\Foreign_Currency_Payments}): the carrier would take the numbers as shop-currency money.
		 *
		 * @return bool whether an order placed now would be stored in another currency than the shop's.
		 */
		private static function is_buyer_currency_foreign(): bool {
			return function_exists( 'get_woocommerce_currency' )
				&& Order_Currency::is_foreign_code( (string) get_woocommerce_currency() );
		}

		/**
		 * @return float what the cart's goods cost after the discounts; 0 without a cart (the admin, a REST call) —
		 *               the mode arises only at checkout.
		 */
		private static function goods_total(): float {

			$woo  = self::wc();
			$cart = null !== $woo && isset( $woo->cart ) && is_object( $woo->cart ) ? $woo->cart : null;

			return null === $cart ? 0.0 : (float) $cart->get_cart_contents_total();
		}

		/**
		 * The line that held an amount before the edit, when the edit writes the same rate at a price of 0.
		 *
		 * @param array                $before the {@see self::due()} `lines` before the edit.
		 * @param array<string, mixed> $line   the shipping line the edit writes: `method_id`, `instance_id`, `cost`.
		 * @return array|null the entry of `$before`, `null` for a changed rate or a real price.
		 */
		private static function kept_line( array $before, array $line ): ?array {

			if ( (float) $line['cost'] > 0 ) {
				return null;
			}

			foreach ( $before as $entry ) {
				if ( (string) $entry['line']->get_method_id() === (string) $line['method_id'] && (int) $entry['line']->get_instance_id() === (int) $line['instance_id'] ) {
					return $entry;
				}
			}

			return null;
		}

		/**
		 * @param array|null $kept    {@see self::kept_line()}.
		 * @param string     $payment the payment method the order will have.
		 * @return string|null the sentence that refuses an edit which would drop the kept amount.
		 */
		private static function refusal_for( ?array $kept, string $payment ): ?string {

			if ( null === $kept || self::is_gateway_enabled( $payment ) ) {
				return null;
			}

			return __( 'Доставка этого заказа оплачивается при получении, и при другом способе оплаты эта сумма пропала бы. Верните прежний способ оплаты или укажите цену доставки.', 'woodev-plugin-framework' );
		}

		/**
		 * The order-side conditions of {@see self::applies()}: the payment method, the currency, the goods and the carrier.
		 * There is no cart in the admin: the order's goods stand in for the cart, `$package` for the package.
		 *
		 * @param \WC_Order               $order   the order, its payment method and goods already set.
		 * @param \WC_Order_Item_Shipping $item    the shipping line.
		 * @param array                   $package the package the carrier is asked about.
		 * @return bool
		 */
		private static function is_open_for_order( \WC_Order $order, \WC_Order_Item_Shipping $item, array $package ): bool {

			$payment = (string) $order->get_payment_method();
			$goods   = 0.0;

			/** @var \WC_Order_Item_Product $product_line */
			foreach ( $order->get_items() as $product_line ) {
				$goods += (float) $product_line->get_total();
			}

			$method = self::$has_carrier ? Order_Currency::rate_method( $item->get_method_id() . ':' . $item->get_instance_id() ) : null;

			if ( null === $method || ! self::is_gateway_enabled( $payment ) || Order_Currency::is_foreign_code( (string) $order->get_currency() ) || $goods <= 0 ) {
				return false;
			}

			return $method->can_collect_delivery_on_receipt( $package );
		}

		/**
		 * The tax WooCommerce charges on the shipping line at its current price, calculated the way
		 * `WC_Abstract_Order::calculate_taxes()` does it for a shipping item — the order's tax location, its VAT exemption
		 * and the resolved shipping tax class — but for this one line, which is not saved. The order itself is neither
		 * recalculated nor saved: `calculate_taxes()` ends in a save of the whole order, and at this point the amount is not
		 * on the line yet.
		 *
		 * @param \WC_Order               $order the order, the line on it.
		 * @param \WC_Order_Item_Shipping $item  the shipping line, at the price to tax.
		 * @return float `0` where taxes are off, the order is exempt or the line is not taxable.
		 *
		 * @throws \DomainException when the tax cannot be calculated: the amount is then not guessed.
		 */
		private static function shipping_tax( \WC_Order $order, \WC_Order_Item_Shipping $item ): float {

			if ( ! wc_tax_enabled() ) {
				return 0.0;
			}

			try {
				// the filter WooCommerce applies to the order's exemption
				if ( (bool) apply_filters( 'woocommerce_order_is_vat_exempt', 'yes' === $order->get_meta( 'is_vat_exempt' ), $order ) ) {
					return 0.0;
				}

				$tax_class = get_option( 'woocommerce_shipping_tax_class' );

				if ( 'inherit' === $tax_class ) {
					$found     = array_intersect( array_merge( [ '' ], \WC_Tax::get_tax_class_slugs() ), $order->get_items_tax_classes() );
					$tax_class = [] !== $found ? current( $found ) : false;

					// an order without product lines has no class to inherit: the standard one
					if ( false === $tax_class && [] === $order->get_items() ) {
						$tax_class = '';
					}
				}

				if ( false === $tax_class ) {
					return 0.0;
				}

				// WooCommerce's own tax location of the order (the billing or shipping address, the shop base for a pickup)
				$location = new \ReflectionMethod( $order, 'get_tax_location' );

				if ( PHP_VERSION_ID < 80100 ) {
					$location->setAccessible( true );
				}

				$item->calculate_taxes( array_merge( (array) $location->invoke( $order ), [ 'tax_class' => (string) $tax_class ] ) );

				return (float) $item->get_total_tax();
			} catch ( \Throwable $exception ) {
				throw new \DomainException( __( 'Не удалось рассчитать налог на доставку, поэтому сумма доставки при получении не сохранена. Попробуйте ещё раз.', 'woodev-plugin-framework' ), 0, $exception ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a sentence for the manager, escaped where it is shown.
			}
		}

		/**
		 * Writes the amount the recipient pays onto a shipping line, as {@see self::move_cost_to_rate_meta()} writes it onto a rate.
		 *
		 * @param \WC_Order_Item_Shipping $item    the line.
		 * @param float                   $amount  what the recipient pays, tax included.
		 * @param float                   $tax     the tax part of it.
		 * @param string                  $payment the payment method id.
		 * @return void
		 */
		private static function put_amount( \WC_Order_Item_Shipping $item, float $amount, float $tax, string $payment ): void {
			$item->update_meta_data( self::META_AMOUNT, self::decimal( $amount ) );
			$item->update_meta_data( self::META_TAX, self::decimal( $tax ) );
			$item->update_meta_data( self::META_GATEWAY, $payment );
		}

		/**
		 * Recomputes the derived order meta from the shipping lines — deleted when no line carries an amount — after
		 * making sure every such line was priced for the gateway the order is paid by.
		 *
		 * @param \WC_Order $order the order being built.
		 * @return bool whether the order meta changed.
		 *
		 * @throws \Exception when a shipping line was priced for another payment method than the order's.
		 */
		private static function sync_order( \WC_Order $order ): bool {

			$due     = self::due( $order );
			$payment = (string) $order->get_payment_method();

			foreach ( $due['lines'] as $line ) {
				if ( $line['gateway'] !== $payment ) {
					self::forget_cached_rates();

					throw self::refusal(); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it is shown.
				}
			}

			$stored = (string) $order->get_meta( self::ORDER_META_TOTAL );
			$total  = $due['amount'] > 0 ? self::decimal( $due['amount'] ) : '';

			if ( $stored === $total ) {
				return false;
			}

			if ( '' === $total ) {
				$order->delete_meta_data( self::ORDER_META_TOTAL );
			} else {
				$order->update_meta_data( self::ORDER_META_TOTAL, $total );
			}

			return true;
		}

		/**
		 * The error that stops an order whose delivery nobody would collect: the Store API's own exception where it
		 * exists, so the block checkout shows the sentence instead of a server error.
		 *
		 * @return \Exception
		 */
		private static function refusal(): \Exception {

			$message   = __( 'The delivery price was calculated for another payment method. Please refresh the page and try again.', 'woodev-plugin-framework' );
			$exception = '\\Automattic\\WooCommerce\\StoreApi\\Exceptions\\RouteException';

			if ( doing_action( 'woocommerce_store_api_checkout_order_processed' ) && class_exists( $exception ) ) {
				return new $exception( self::ERROR_CODE, esc_html( $message ), 409 );
			}

			return new \Exception( $message );
		}

		/**
		 * Makes the next request price the delivery again: drops the rates WooCommerce keeps in the session and has
		 * the classic order form refresh its totals.
		 *
		 * @return void
		 */
		private static function forget_cached_rates(): void {

			$woo     = self::wc();
			$session = self::session();

			if ( null === $woo || null === $session ) {
				return;
			}

			$shipping = is_callable( [ $woo, 'shipping' ] ) ? $woo->shipping() : null;
			$packages = is_object( $shipping ) ? (array) $shipping->get_packages() : [];

			foreach ( array_keys( $packages ) as $key ) {
				$session->set( 'shipping_for_package_' . $key, null );
			}

			$session->set( 'refresh_totals', true );
		}

		/**
		 * Keeps the registry in step with one gateway's settings option.
		 *
		 * @param mixed $option the option name.
		 * @param mixed $value  the value it now holds, `null` once deleted.
		 * @return void
		 */
		private static function track( $option, $value ): void {

			// every option write on the site passes here: the cheapest test goes first
			if ( ! is_string( $option ) || 0 !== strncmp( $option, 'woocommerce_', 12 ) || 1 !== preg_match( '/^woocommerce_(.+)_settings$/', $option, $matches ) ) {
				return;
			}

			$gateway_id = $matches[1];
			$registry   = self::registry();
			$is_on      = is_array( $value ) && 'yes' === ( $value[ self::OPTION_ENABLED ] ?? '' );

			if ( $is_on === isset( $registry[ $gateway_id ] ) ) {
				return;
			}

			if ( $is_on ) {
				$registry[ $gateway_id ] = true;
			} else {
				unset( $registry[ $gateway_id ] );
			}

			if ( [] === $registry ) {
				delete_option( self::REGISTRY_OPTION );
			} else {
				update_option( self::REGISTRY_OPTION, $registry );
			}
		}

		/**
		 * @return array<string, true>
		 */
		private static function registry(): array {

			$registry = get_option( self::REGISTRY_OPTION, [] );

			return is_array( $registry ) ? $registry : [];
		}

		/**
		 * @return \WC_Order|null the order of the pay-for-order page being shown or paid, `null` anywhere else.
		 */
		private static function order_to_pay(): ?\WC_Order {

			if ( null !== self::$order_to_pay_for_tests ) {
				return ( self::$order_to_pay_for_tests )();
			}

			if ( ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( 'order-pay' ) ) {
				return null;
			}

			$order = wc_get_order( absint( get_query_var( 'order-pay' ) ) );

			return $order instanceof \WC_Order ? $order : null;
		}

		/**
		 * @param string $gateway_id payment gateway id.
		 * @return object|null the registered gateway, `null` when WooCommerce knows none by that id.
		 */
		private static function gateway( string $gateway_id ): ?object {

			$woo      = self::wc();
			$registry = null !== $woo && is_callable( [ $woo, 'payment_gateways' ] ) ? $woo->payment_gateways() : null;
			$gateways = is_object( $registry ) && is_callable( [ $registry, 'payment_gateways' ] ) ? (array) $registry->payment_gateways() : [];
			$gateway  = $gateways[ $gateway_id ] ?? null;

			return is_object( $gateway ) ? $gateway : null;
		}

		/**
		 * @param float $amount an amount of money.
		 * @return string the amount at the shop's price decimals, the same text on every request.
		 */
		private static function decimal( float $amount ): string {
			return number_format( Order_Amount::normalize( $amount ), wc_get_price_decimals(), '.', '' );
		}

		/**
		 * The payment method WooCommerce's session holds, or `''` without a session.
		 *
		 * @return string
		 */
		private static function session_payment_method(): string {

			$session = self::session();
			$chosen  = null === $session ? null : $session->get( Fee_Payments::PACKAGE_KEY );

			return is_string( $chosen ) ? $chosen : '';
		}

		/**
		 * @return object|null the WooCommerce session, `null` in the admin or a REST call without one.
		 */
		private static function session(): ?object {

			$woo     = self::wc();
			$session = null !== $woo && isset( $woo->session ) ? $woo->session : null;

			return is_object( $session ) ? $session : null;
		}

		/**
		 * @return object|null the `WooCommerce` instance, `null` when WooCommerce is not loaded.
		 */
		private static function wc(): ?object {

			if ( null !== self::$runtime ) {
				return self::$runtime;
			}

			$woo = function_exists( 'WC' ) ? WC() : null;

			return is_object( $woo ) ? $woo : null;
		}
	}

endif;
