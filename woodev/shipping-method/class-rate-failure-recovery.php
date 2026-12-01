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
	 * the carrier again. Nothing is invalidated before that: a submit calculates shipping more than once, and
	 * an unchanged package keeps its list. WooCommerce still recalculates within the request when its package
	 * hash changes — a choice moved off a pickup rate drops the point from the package — and asks again; a list
	 * that calculation stored healthy, under another hash, is not forgotten. A «failure mark» in the package
	 * hash (the shape of {@see Checkout\Checkout_Handler::add_location_provenance_to_packages()}) would force
	 * such a call on every calculation, and the mark would be session state itself. The list is removed before
	 * the session save of `shutdown`, so the request does not leave it stored for a concurrent one to write back
	 * (a submit that passes validation saves the session earlier; the `shutdown` save then removes it). Classic
	 * and block checkout share this path.
	 *
	 * THE BUYER IS TOLD WHEN THEIR CHOICE IS THE ONE LOST. By then WooCommerce has moved the choice to another
	 * rate, so an order submitted in that request would be refused for a misleading reason, or placed with a
	 * delivery the buyer did not choose. The submit is refused with an explanation instead, and the order form
	 * is refreshed: `refresh_totals` on the classic checkout, a 409 answer carrying the cart on the block one.
	 * Failures and choices are kept per package key: two packages may choose the same rate.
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
		 * @var array<string, array<string, bool>> package fingerprint => rate ids (`method_id:instance_id`) of
		 *                                         the methods that failed on it in the calculation under way
		 */
		private static array $failed_packages = [];

		/**
		 * @var array<int|string, array<string, bool>> package key => rate ids of the methods that failed on it
		 */
		private static array $failed_rate_ids = [];

		/**
		 * @var array<string, string> session key => WooCommerce's `package_hash` of the failed list stored there
		 */
		private static array $failed_lists = [];

		/**
		 * @var array<int|string, string> package key => the buyer's choice there when its method failed
		 */
		private static array $lost_choices = [];

		/**
		 * @var bool whether this request is a block checkout order (`POST /wc/store/…/checkout`) not yet refused
		 */
		private static bool $block_order = false;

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
			add_filter( 'rest_request_before_callbacks', [ self::class, 'note_store_api_order' ], 10, 3 );
			// Both run before WooCommerce resolves the payment method, which would refuse first, with a payment
			// error, when the lost delivery was the only one that method is limited to.
			add_action( 'woocommerce_store_api_cart_errors', [ self::class, 'add_store_api_cart_error' ] );
			// The calculation that failed may come after the cart validation (WooCommerce below 11.3 validates first).
			add_action( 'woocommerce_store_api_checkout_update_order_meta', [ self::class, 'refuse_store_api_order' ] );
		}

		/**
		 * Records a failed calculation: which package, which method.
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

			// The admin order wizard rates without a customer session: there is no list to forget.
			if ( null === self::session() || ! is_array( $package ) || ! $method instanceof \WC_Shipping_Method ) {
				return;
			}

			self::$failed_packages[ self::fingerprint( $package ) ][ (string) $method->get_rate_id() ] = true;

			add_action( 'shutdown', [ self::class, 'forget_failed_rate_lists' ], self::SHUTDOWN_PRIORITY );
		}

		/**
		 * Learns the package keys of the calculation's failures — WooCommerce gives a shipping method none — with
		 * the lists they left and the choices they take away. It runs once the packages are calculated and stored,
		 * before WooCommerce moves a choice off a rate that is gone.
		 *
		 * A failed list is remembered by the `package_hash` WooCommerce stored it under, its own cache key: what
		 * that hash ignores differs between WooCommerce releases and is filterable.
		 *
		 * @internal Hooked on `woocommerce_shipping_packages`; not for direct calls.
		 *
		 * @since 2.1.32
		 *
		 * @param mixed $packages the calculated packages, keyed by package key.
		 * @return mixed the packages, untouched.
		 */
		public static function mark_failed_package_lists( $packages ) {

			$session = self::session();

			if ( [] === self::$failed_packages || null === $session || ! is_array( $packages ) ) {
				return $packages;
			}

			$chosen = (array) $session->get( 'chosen_shipping_methods' );

			foreach ( $packages as $key => $package ) {

				$failed = is_array( $package ) ? self::$failed_packages[ self::fingerprint( $package ) ] ?? [] : [];

				if ( [] === $failed ) {
					continue;
				}

				$hash = self::stored_hash( 'shipping_for_package_' . $key );

				if ( null !== $hash ) {
					self::$failed_lists[ 'shipping_for_package_' . $key ] = $hash;
				}

				self::$failed_rate_ids[ $key ] = $failed + ( self::$failed_rate_ids[ $key ] ?? [] );

				$choice = $chosen[ $key ] ?? null;

				// The first one stands: a later calculation sees the choice WooCommerce has already moved.
				if ( ! isset( self::$lost_choices[ $key ] ) && is_string( $choice ) && self::is_rate_of_any( $choice, $failed ) ) {
					self::$lost_choices[ $key ] = $choice;
				}
			}

			// These failures belonged to this calculation: a later one that fails records its own.
			self::$failed_packages = [];

			return $packages;
		}

		/**
		 * Removes the stored rate lists of the failed packages, so the next calculation asks the carrier again.
		 * A slot another calculation has since stored under a different hash holds another list and is kept.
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

			foreach ( self::$failed_lists as $key => $hash ) {
				if ( self::stored_hash( $key ) === $hash ) {
					$session->set( $key, null );
				}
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

			foreach ( (array) ( $data['shipping_method'] ?? [] ) as $key => $posted ) {

				if ( ! is_string( $posted ) || ! self::is_rate_of_any( $posted, self::$failed_rate_ids[ $key ] ?? [] ) ) {
					continue;
				}

				if ( self::is_still_chosen( $key, $posted ) ) {
					continue;
				}

				$errors->add( self::ERROR_CODE, self::message() );
				$session->set( 'refresh_totals', true );

				return;
			}
		}

		/**
		 * Notes that this request places a block checkout order; a draft save (`PUT`) and the cart do not.
		 *
		 * @internal Hooked on `rest_request_before_callbacks`; not for direct calls.
		 *
		 * @since 2.1.32
		 *
		 * @param mixed $response the response so far, passed through.
		 * @param mixed $handler  the route handler (unused).
		 * @param mixed $request  the REST request.
		 * @return mixed the response, untouched.
		 */
		public static function note_store_api_order( $response, $handler, $request ) {

			if ( $request instanceof \WP_REST_Request && preg_match( '#^/wc/store(/v\d+)?/checkout/?$#', (string) $request->get_route() ) ) {
				self::$block_order = 'POST' === strtoupper( (string) $request->get_method() );
			}

			return $response;
		}

		/**
		 * Refuses a block checkout order at the cart validation, with the error WooCommerce answers 409 and the
		 * current cart for.
		 *
		 * @internal Hooked on `woocommerce_store_api_cart_errors`; not for direct calls.
		 *
		 * @since 2.1.32
		 *
		 * @param mixed $errors the cart errors.
		 * @return void
		 */
		public static function add_store_api_cart_error( $errors ): void {

			if ( $errors instanceof \WP_Error && self::take_block_refusal() ) {
				$errors->add( self::ERROR_CODE, self::message() );
			}
		}

		/**
		 * Refuses a block checkout order whose delivery was lost after the cart validation had passed.
		 *
		 * @internal Hooked on `woocommerce_store_api_checkout_update_order_meta`; not for direct calls.
		 *
		 * @since 2.1.32
		 *
		 * @return void
		 *
		 * @throws \Exception the Store API's `RouteException` when the buyer's delivery was lost.
		 */
		public static function refuse_store_api_order(): void {

			$exception = '\\Automattic\\WooCommerce\\StoreApi\\Exceptions\\RouteException';

			if ( class_exists( $exception ) && self::take_block_refusal() ) {
				throw new $exception( self::ERROR_CODE, esc_html( self::message() ), 409 );
			}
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
			self::$failed_rate_ids = [];
			self::$failed_lists    = [];
			self::$lost_choices    = [];
			self::$block_order     = false;
		}

		/**
		 * Whether this block checkout order must be refused. Answers yes once: the 409 response builds the cart,
		 * which runs the cart validation again, and the sentence must not be said twice.
		 *
		 * @return bool
		 */
		private static function take_block_refusal(): bool {

			if ( ! self::$block_order ) {
				return false;
			}

			foreach ( self::$lost_choices as $key => $rate_id ) {

				if ( self::is_still_chosen( $key, $rate_id ) ) {
					continue;
				}

				self::$block_order = false;

				return true;
			}

			return false;
		}

		/**
		 * Whether the package at `$key` still has `$rate_id` chosen and on offer: a later calculation of the
		 * same request may have brought the rate back before WooCommerce moved the choice.
		 *
		 * @param int|string $key     package key.
		 * @param string     $rate_id a rate id.
		 * @return bool
		 */
		private static function is_still_chosen( $key, string $rate_id ): bool {

			$session = self::session();
			$chosen  = null === $session ? [] : (array) $session->get( 'chosen_shipping_methods' );

			if ( ( $chosen[ $key ] ?? null ) !== $rate_id ) {
				return false;
			}

			$packages = (array) WC()->shipping()->get_packages();

			// A key the last calculation did not cover has no list to contradict the choice.
			return ! isset( $packages[ $key ] ) || isset( $packages[ $key ]['rates'][ $rate_id ] );
		}

		/**
		 * The `package_hash` WooCommerce stored the slot's rate list under, or `null` when it holds none.
		 *
		 * @param string $key session key, `shipping_for_package_N`.
		 * @return string|null
		 */
		private static function stored_hash( string $key ): ?string {

			$session = self::session();
			$stored  = null === $session ? null : $session->get( $key );

			return is_array( $stored ) && is_string( $stored['package_hash'] ?? null ) ? $stored['package_hash'] : null;
		}

		/**
		 * Finds, within one calculation, the finished package a method was given: it is the same array but for the
		 * rates, which fill up as the methods answer. Only a way to its package key — what the stored list is, is
		 * told by WooCommerce's own hash ({@see self::stored_hash()}).
		 *
		 * @param array<string, mixed> $package a shipping package.
		 * @return string
		 */
		private static function fingerprint( array $package ): string {

			unset( $package['rates'] );

			foreach ( (array) ( $package['contents'] ?? [] ) as $item_key => $item ) {
				unset( $package['contents'][ $item_key ]['data'] );
			}

			return md5( (string) wp_json_encode( $package ) );
		}

		/**
		 * Whether `$rate_id` is the own rate, or a suffixed one, of any of the methods.
		 *
		 * @param string              $rate_id         a rate id.
		 * @param array<string, bool> $method_rate_ids keyed by the methods' `method_id:instance_id`.
		 * @return bool
		 */
		private static function is_rate_of_any( string $rate_id, array $method_rate_ids ): bool {

			foreach ( array_keys( $method_rate_ids ) as $method_rate_id ) {
				if ( $rate_id === (string) $method_rate_id || 0 === strpos( $rate_id, $method_rate_id . ':' ) ) {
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
			return __( 'The cost of the chosen delivery method could not be recalculated. Please check the delivery and payment methods and place the order again.', 'woodev-plugin-framework' );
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
