<?php
/**
 * Recovery after a carrier failed while a rate was being recalculated (#2121).
 *
 * @package Woodev\Framework\Shipping
 */

namespace Woodev\Framework\Shipping;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( __NAMESPACE__ . '\Rate_Failure_Recovery' ) ) :

	/**
	 * Keeps one failed carrier request from sticking to the customer's checkout.
	 *
	 * THE DEFECT. A method whose carrier call throws adds no rate, and WooCommerce stores that shortened list
	 * in the session under the package hash (`WC_Shipping::calculate_shipping_for_package()`:
	 * `shipping_for_package_N`). Nothing about the package changed, so the carrier is never asked again; from
	 * WooCommerce 11.2.2 the buyer's posted rate is also refused as unlisted, and the checkout answers with a
	 * consequential error («Invalid payment method») however many times it is repeated.
	 *
	 * THE LIST IS FORGOTTEN, AT THE END OF THE REQUEST. The stored list of every package a carrier failed on is
	 * removed on `shutdown`, before WooCommerce saves the session (priority 20), so the next calculation asks
	 * the carrier again. Within the failing request the list stays as it is: a submit calculates shipping more
	 * than once, and invalidating at once would call a carrier that is down again each time and could answer
	 * differently halfway through. A «failure mark» in the package hash (the shape of
	 * {@see Checkout\Checkout_Handler::add_location_provenance_to_packages()}) would do exactly that, and the
	 * mark would be session state itself. The list is removed before the session save of `shutdown`, so the
	 * request does not leave it stored for a concurrent one to write back (a submit that passes validation
	 * saves the session earlier; the `shutdown` save then removes it). Classic and block checkout share this path.
	 *
	 * THE BUYER IS TOLD WHEN THEIR CHOICE IS THE ONE LOST. By then WooCommerce has moved the choice to another
	 * rate, so an order submitted in that request would be refused for a misleading reason, or placed with a
	 * delivery the buyer did not choose. The submit is refused with an explanation instead, and the order form
	 * is refreshed: `refresh_totals` on the classic checkout, a 409 answer carrying the cart on the block one.
	 *
	 * Static and fleet-wide: every shipping plugin calls {@see self::register()}, WordPress keeps one copy of a
	 * static callback, and the per-request state is shared.
	 *
	 * @since 2.1.32
	 */
	final class Rate_Failure_Recovery {

		/**
		 * The `shutdown` priority the lists are forgotten at — before WooCommerce saves the session (20).
		 */
		public const SHUTDOWN_PRIORITY = 5;

		/**
		 * The error code of a refused checkout, classic and Store API alike.
		 */
		public const ERROR_CODE = 'woodev_shipping_rate_recalculation_failed';

		/**
		 * @var array<string, bool> fingerprints of the packages a carrier failed on in this request
		 */
		private static array $failed_packages = [];

		/**
		 * @var array<string, bool> session keys of the rate lists to forget
		 */
		private static array $stale_keys = [];

		/**
		 * @var array<string, bool> rate ids (`method_id:instance_id`) of the methods that failed
		 */
		private static array $failed_rate_ids = [];

		/**
		 * @var array<string, bool> rate ids that were the buyer's choice when their method failed
		 */
		private static array $lost_choices = [];

		/**
		 * Wires the hooks; calling it again changes nothing.
		 *
		 * @since 2.1.32
		 *
		 * @return void
		 */
		public static function register(): void {
			add_action( 'woodev_shipping_method_rate_calculation_failed', [ self::class, 'remember_failure' ], 10, 3 );
			// First in line: another filter may merge or re-key the packages, and the session keys are these.
			add_filter( 'woocommerce_shipping_packages', [ self::class, 'mark_failed_package_lists' ], PHP_INT_MIN );
			add_action( 'woocommerce_after_checkout_validation', [ self::class, 'validate_classic_checkout' ], 10, 2 );
			add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ self::class, 'refuse_store_api_order' ], 10, 2 );
		}

		/**
		 * Records a failed calculation: which package, which method, and whether it was the buyer's choice.
		 *
		 * @internal Hooked on `woodev_shipping_method_rate_calculation_failed`; not for direct calls.
		 *
		 * @since 2.1.32
		 *
		 * @param mixed $exception the carrier's failure (unused).
		 * @param mixed $package   the package the method was rating.
		 * @param mixed $method    the method that failed.
		 * @return void
		 */
		public static function remember_failure( $exception, $package, $method ): void {

			$session = self::session();

			// The admin order wizard rates without a customer session: there is no list to forget.
			if ( null === $session || ! is_array( $package ) || ! $method instanceof \WC_Shipping_Method ) {
				return;
			}

			self::$failed_packages[ self::fingerprint( $package ) ] = true;

			$rate_id = (string) $method->get_rate_id();

			self::$failed_rate_ids[ $rate_id ] = true;

			// Read now: WooCommerce moves the choice to another rate only after the package is calculated.
			foreach ( (array) $session->get( 'chosen_shipping_methods' ) as $chosen ) {
				if ( is_string( $chosen ) && self::is_rate_of( $chosen, $rate_id ) ) {
					self::$lost_choices[ $chosen ] = true;
				}
			}

			add_action( 'shutdown', [ self::class, 'forget_failed_rate_lists' ], self::SHUTDOWN_PRIORITY );
		}

		/**
		 * Names the session keys of the failed packages: WooCommerce gives a shipping method no package key.
		 *
		 * @internal Hooked on `woocommerce_shipping_packages`; not for direct calls.
		 *
		 * @since 2.1.32
		 *
		 * @param mixed $packages the calculated packages, keyed by package key.
		 * @return mixed the packages, untouched.
		 */
		public static function mark_failed_package_lists( $packages ) {

			if ( [] === self::$failed_packages || ! is_array( $packages ) ) {
				return $packages;
			}

			foreach ( $packages as $key => $package ) {
				if ( is_array( $package ) && isset( self::$failed_packages[ self::fingerprint( $package ) ] ) ) {
					self::$stale_keys[ 'shipping_for_package_' . $key ] = true;
				}
			}

			return $packages;
		}

		/**
		 * Removes the stored rate lists of the failed packages, so the next calculation asks the carrier again.
		 *
		 * @internal Hooked on `shutdown`; not for direct calls.
		 *
		 * @since 2.1.32
		 *
		 * @return void
		 */
		public static function forget_failed_rate_lists(): void {

			$session = self::session();

			if ( null === $session ) {
				return;
			}

			foreach ( array_keys( self::$stale_keys ) as $key ) {
				$session->set( $key, null );
			}
		}

		/**
		 * Refuses a classic checkout whose posted delivery could not be recalculated, and refreshes the form.
		 *
		 * @internal Hooked on `woocommerce_after_checkout_validation`; not for direct calls.
		 *
		 * @since 2.1.32
		 *
		 * @param mixed $data   the posted checkout data.
		 * @param mixed $errors the validation errors.
		 * @return void
		 */
		public static function validate_classic_checkout( $data, $errors ): void {

			$session = self::session();

			if ( [] === self::$failed_rate_ids || null === $session || ! $errors instanceof \WP_Error || ! is_array( $data ) ) {
				return;
			}

			$chosen   = (array) $session->get( 'chosen_shipping_methods' );
			$packages = (array) WC()->shipping()->get_packages();

			foreach ( (array) ( $data['shipping_method'] ?? [] ) as $key => $posted ) {

				if ( ! is_string( $posted ) || ! self::has_failed( $posted ) ) {
					continue;
				}

				// A later calculation of the same request may have brought the rate back and kept the choice.
				if ( ( $chosen[ $key ] ?? null ) === $posted && isset( $packages[ $key ]['rates'][ $posted ] ) ) {
					continue;
				}

				$errors->add( self::ERROR_CODE, self::message() );
				$session->set( 'refresh_totals', true );

				return;
			}
		}

		/**
		 * Refuses a block checkout order whose chosen delivery could not be recalculated.
		 *
		 * Answers 409, the status the Store API returns the current cart with, so the form shows the rates that
		 * are really on offer. A draft save (`PUT`) fires the same hook and is left alone.
		 *
		 * @internal Hooked on `woocommerce_store_api_checkout_update_order_from_request`; not for direct calls.
		 *
		 * @since 2.1.32
		 *
		 * @param mixed $order   the draft order (unused).
		 * @param mixed $request the Store API request.
		 * @return void
		 *
		 * @throws \Exception the Store API's `RouteException` when the buyer's delivery was lost.
		 */
		public static function refuse_store_api_order( $order, $request ): void {

			$session   = self::session();
			$exception = '\\Automattic\\WooCommerce\\StoreApi\\Exceptions\\RouteException';

			if ( [] === self::$lost_choices || null === $session || ! $request instanceof \WP_REST_Request
				|| 'POST' !== strtoupper( (string) $request->get_method() ) || ! class_exists( $exception ) ) {
				return;
			}

			if ( [] === array_diff( array_keys( self::$lost_choices ), (array) $session->get( 'chosen_shipping_methods' ) ) ) {
				return;
			}

			throw new $exception( self::ERROR_CODE, esc_html( self::message() ), 409 );
		}

		/**
		 * Forgets the per-request state. Tests only.
		 *
		 * @internal
		 *
		 * @since 2.1.32
		 *
		 * @return void
		 */
		public static function reset(): void {
			self::$failed_packages = [];
			self::$stale_keys      = [];
			self::$failed_rate_ids = [];
			self::$lost_choices    = [];
		}

		/**
		 * What identifies a package between the method's call and the finished list: its items and destination.
		 * The rest differs on the way (`rates` fills up as the methods answer).
		 *
		 * @param array<string, mixed> $package a shipping package.
		 * @return string
		 */
		private static function fingerprint( array $package ): string {
			return md5( (string) wp_json_encode( [ array_keys( (array) ( $package['contents'] ?? [] ) ), $package['destination'] ?? [] ] ) );
		}

		/**
		 * Whether `$rate_id` is the method's own rate or one of its suffixed rates.
		 *
		 * @param string $rate_id        a rate id.
		 * @param string $method_rate_id the method's `method_id:instance_id`.
		 * @return bool
		 */
		private static function is_rate_of( string $rate_id, string $method_rate_id ): bool {
			return $rate_id === $method_rate_id || 0 === strpos( $rate_id, $method_rate_id . ':' );
		}

		/**
		 * Whether `$rate_id` belongs to a method that failed in this request.
		 *
		 * @param string $rate_id a rate id.
		 * @return bool
		 */
		private static function has_failed( string $rate_id ): bool {

			foreach ( array_keys( self::$failed_rate_ids ) as $method_rate_id ) {
				if ( self::is_rate_of( $rate_id, (string) $method_rate_id ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * What the buyer reads when the submit is refused.
		 *
		 * @return string
		 */
		private static function message(): string {
			return __( 'Не удалось пересчитать стоимость выбранного способа доставки. Проверьте способы доставки и оплаты и оформите заказ ещё раз.', 'woodev-plugin-framework' );
		}

		/**
		 * The customer's session, or `null` when this request has none.
		 *
		 * @return object|null
		 */
		private static function session(): ?object {
			$woocommerce = function_exists( 'WC' ) ? WC() : null;

			return is_object( $woocommerce ) && isset( $woocommerce->session ) && is_object( $woocommerce->session ) ? $woocommerce->session : null;
		}
	}

endif;
