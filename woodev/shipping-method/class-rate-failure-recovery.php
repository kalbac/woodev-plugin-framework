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
	 * delivery the buyer did not choose. The submit is refused with an explanation instead — in place of
	 * WooCommerce's «Invalid payment method», which a method limited to the lost delivery would raise — and the
	 * order form is refreshed: `refresh_totals` on the classic checkout, a 409 answer carrying the cart on the
	 * block one. Failures and choices are kept per package key: two packages may choose the same rate.
	 *
	 * THE LOST CHOICE IS HELD, SO REPEATING THE ORDER NEVER PLACES ANOTHER DELIVERY (#2126). The choice is
	 * kept in the session, and while it is held:
	 * - the lost rate is offered again — a submit that does not carry it is refused, and the rate is selected
	 *   back (the classic page is reloaded, so it shows the selection; the block answer carries it in the cart);
	 * - it is still not offered — every submit is refused, however often it is repeated.
	 * The hold ends when the buyer picks a delivery themselves (order form, cart page, block checkout or cart),
	 * when the cart is emptied or its last item removed, and once none of the goods it was lost for is in the
	 * cart. It follows those goods when removing a parcel re-keys the packages.
	 *
	 * ONLY A CHOICE BETWEEN RATES IS A PICK. A form posts its selection with every refresh, and WooCommerce renders
	 * a lone rate as a hidden input, so a posted value counts when other rates were listed beside it and it is
	 * not what the buyer already had in front of them. A buyer left with a single rate cannot pick it: they wait
	 * for the lost one to return, or empty the cart. The refusal says so.
	 *
	 * Restoring the choice alone would not do: WooCommerce drops a chosen rate that is not offered, and a
	 * choice restored in a request that renders no form would differ from the screen.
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
		 * The session key of the held choices: package key => `rate` (the buyer's lost rate id), `shown` (the rate
		 * last put in front of them: by a refusal, or by the classic order form), `lines` (the cart item keys of
		 * the package it was lost for).
		 */
		private const HELD_SESSION_KEY = 'woodev_shipping_lost_choices';

		/** A refusal reason: the submitted delivery failed in this very request. */
		private const REASON_FAILED = 'failed';

		/** A refusal reason: the held delivery is offered again and has been selected back. */
		private const REASON_RESTORED = 'restored';

		/** A refusal reason: the held delivery is still not offered. */
		private const REASON_UNAVAILABLE = 'unavailable';

		/** A refusal reason: the held delivery is still not offered, and there are no two rates to choose between. */
		private const REASON_NO_ALTERNATIVE = 'no_alternative';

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
		 * @var array<int|string, mixed>|null the selected deliveries when a Store API rate selection began; `null`
		 *                                    outside one
		 */
		private static ?array $selection_before = null;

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
			// First in line: the only «payment» error there yet is WooCommerce's own, which the refusal replaces.
			add_action( 'woocommerce_after_checkout_validation', [ self::class, 'validate_classic_checkout' ], PHP_INT_MIN, 2 );
			add_filter( 'rest_request_before_callbacks', [ self::class, 'note_store_api_order' ], 10, 3 );
			// A delivery the buyer picks themselves ends the hold; so does an emptied cart (a placed order).
			add_action( 'woocommerce_checkout_update_order_review', [ self::class, 'note_classic_choice' ] );
			// ahead of WooCommerce's own handler, which stores the pick and ends the request
			add_action( 'wc_ajax_update_shipping_method', [ self::class, 'note_cart_choice' ], 5 );
			add_action( 'woocommerce_store_api_cart_select_shipping_rate', [ self::class, 'note_block_choice' ], 10, 2 );
			// what the classic order form shows from now on: its posting that again is no pick
			add_action( 'woocommerce_review_order_after_shipping', [ self::class, 'note_rendered_choices' ] );
			add_action( 'woocommerce_cart_emptied', [ self::class, 'forget_held_choices' ] );
			// removing the last item empties the cart without that action
			add_action( 'woocommerce_cart_item_removed', [ self::class, 'note_removed_item' ], 10, 2 );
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
		 * Refuses a classic checkout whose delivery could not be recalculated, or was lost that way and is not the
		 * one being ordered ({@see self::refusal_reasons()}), and has the order form brought up to date.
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

			if ( null === $session || ! $errors instanceof \WP_Error || ! is_array( $data ) ) {
				return;
			}

			$posted  = (array) ( $data['shipping_method'] ?? [] );
			$reasons = self::refusal_reasons( $posted, $posted );

			if ( [] === $reasons ) {
				return;
			}

			// WooCommerce's «Invalid payment method» follows from the lost delivery: say what happened instead.
			$errors->remove( 'payment' );
			$errors->add( self::ERROR_CODE, self::message( $reasons ) );

			// A restored choice reloads the page: a refresh would post the old selection back over it.
			$session->set( in_array( self::REASON_RESTORED, $reasons, true ) ? 'reload_checkout' : 'refresh_totals', true );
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

			// WooCommerce stores the buyer's selection before it announces it: note what stood before.
			if ( $request instanceof \WP_REST_Request && preg_match( '#^/wc/store(/v\d+)?/cart/select-shipping-rate/?$#', (string) $request->get_route() ) ) {
				$session                = self::session();
				self::$selection_before = null === $session ? null : (array) $session->get( 'chosen_shipping_methods' );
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

			if ( ! $errors instanceof \WP_Error ) {
				return;
			}

			$message = self::take_block_refusal();

			if ( null !== $message ) {
				$errors->add( self::ERROR_CODE, $message );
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

			if ( ! class_exists( $exception ) ) {
				return;
			}

			$message = self::take_block_refusal();

			if ( null !== $message ) {
				throw new $exception( self::ERROR_CODE, esc_html( $message ), 409 );
			}
		}

		/**
		 * Ends the hold of a package whose delivery the buyer changed on the classic order form: they posted one of
		 * several listed rates that is neither the held one (a form not refreshed since the failure), nor the
		 * selected one, nor the one the form was already showing.
		 *
		 * @internal Hooked on `woocommerce_checkout_update_order_review`; not for direct calls.
		 *
		 * @since 2.1.33
		 *
		 * @return void
		 */
		public static function note_classic_choice(): void {
			self::end_the_holds_picked_away_from( true );
		}

		/**
		 * The same for a delivery changed on the classic cart page, which shows the selected one.
		 *
		 * @internal Hooked on `wc_ajax_update_shipping_method`; not for direct calls.
		 *
		 * @since 2.1.33
		 *
		 * @return void
		 */
		public static function note_cart_choice(): void {

			// WooCommerce's own handler verifies this nonce after this hook; a request it will reject changes nothing.
			if ( check_ajax_referer( 'update-shipping-method', 'security', false ) ) {
				self::end_the_holds_picked_away_from( false );
			}
		}

		/**
		 * Ends the hold of a package the buyer selected another rate for on the block checkout or cart.
		 *
		 * @internal Hooked on `woocommerce_store_api_cart_select_shipping_rate`; not for direct calls.
		 *
		 * @since 2.1.33
		 *
		 * @param mixed $package_id the package selected for; `null` for every package.
		 * @param mixed $rate_id    the selected rate id.
		 * @return void
		 */
		public static function note_block_choice( $package_id, $rate_id ): void {

			$held    = self::held_choices();
			$session = self::session();

			if ( [] === $held || null === $session ) {
				return;
			}

			$chosen = (array) $session->get( 'chosen_shipping_methods' );
			$listed = (array) $session->get( 'previous_shipping_methods' );

			foreach ( $held as $key => $choice ) {

				// What stood selected before the request — a coupon may have moved it since the buyer was refused;
				// the last refusal's snapshot is only the answer when the route did not tell us.
				$before = null === self::$selection_before ? $choice['shown'] : ( self::$selection_before[ $key ] ?? null );

				// WooCommerce ignores a rate it did not list: only a selection that took effect counts.
				if ( ( null === $package_id || (string) $package_id === (string) $key )
					&& ( $chosen[ $key ] ?? null ) === $rate_id
					&& $rate_id !== $before
					&& self::is_one_of_several( $rate_id, $listed[ $key ] ?? [] )
				) {
					unset( $held[ $key ] );
				}
			}

			self::hold_choices( $held );
		}

		/**
		 * Records what the classic order form now shows for each held package.
		 *
		 * @internal Hooked on `woocommerce_review_order_after_shipping`; not for direct calls.
		 *
		 * @since 2.1.33
		 *
		 * @return void
		 */
		public static function note_rendered_choices(): void {

			$held    = self::held_choices();
			$session = self::session();

			if ( [] !== $held && null !== $session ) {
				self::hold_choices( self::with_the_shown_selection( $held, (array) $session->get( 'chosen_shipping_methods' ) ) );
			}
		}

		/**
		 * Ends every hold.
		 *
		 * @internal Hooked on `woocommerce_cart_emptied`; not for direct calls.
		 *
		 * @since 2.1.33
		 *
		 * @return void
		 */
		public static function forget_held_choices(): void {
			self::hold_choices( [] );
		}

		/**
		 * Ends every hold when the removed item was the cart's last one: what comes next is another purchase.
		 *
		 * @internal Hooked on `woocommerce_cart_item_removed`; not for direct calls.
		 *
		 * @since 2.1.33
		 *
		 * @param mixed $cart_item_key the removed item (unused).
		 * @param mixed $cart          the cart it was removed from.
		 * @return void
		 */
		public static function note_removed_item( $cart_item_key, $cart ): void {

			if ( $cart instanceof \WC_Cart && $cart->is_empty() ) {
				self::forget_held_choices();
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
			self::$block_order       = false;
			self::$selection_before = null;
		}

		/**
		 * The sentence this block checkout order is refused with, or `null` to let it pass. Answers once: the 409
		 * response builds the cart, which runs the cart validation again, and the sentence must not be said twice.
		 *
		 * @return string|null
		 */
		private static function take_block_refusal(): ?string {

			if ( ! self::$block_order ) {
				return null;
			}

			// The block order posts no delivery: what the buyer sees is what the last refusal's cart showed.
			$reasons = self::refusal_reasons( self::$lost_choices, null );

			if ( [] === $reasons ) {
				return null;
			}

			self::$block_order = false;

			if ( in_array( self::REASON_RESTORED, $reasons, true ) ) {
				self::recalculate_the_answered_cart();
			}

			return self::message( $reasons );
		}

		/**
		 * Ends the holds whose package the posted classic form picked a delivery for, before WooCommerce stores it.
		 *
		 * @param bool $on_order_form whether the order form posted: what it last rendered is no pick either.
		 * @return void
		 */
		private static function end_the_holds_picked_away_from( bool $on_order_form ): void {

			$held    = self::held_choices();
			$session = self::session();

			if ( [] === $held || null === $session ) {
				return;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the caller's hook: WooCommerce's own check, or ours.
			$posted = isset( $_POST['shipping_method'] ) ? (array) wc_clean( wp_unslash( $_POST['shipping_method'] ) ) : [];
			$chosen = (array) $session->get( 'chosen_shipping_methods' );
			$listed = (array) $session->get( 'previous_shipping_methods' );

			foreach ( $held as $key => $choice ) {

				$pick = $posted[ $key ] ?? null;

				if ( $pick !== $choice['rate']
					&& $pick !== ( $chosen[ $key ] ?? null )
					&& ! ( $on_order_form && $pick === $choice['shown'] )
					&& self::is_one_of_several( $pick, $listed[ $key ] ?? [] )
				) {
					unset( $held[ $key ] );
				}
			}

			self::hold_choices( $held );
		}

		/**
		 * Whether `$rate_id` was listed with at least one other rate: only then could the buyer choose it.
		 *
		 * @param mixed $rate_id a rate id.
		 * @param mixed $listed  the rate ids WooCommerce last listed for the package.
		 * @return bool
		 */
		private static function is_one_of_several( $rate_id, $listed ): bool {
			// as strings: `array_keys()` made an integer of a numeric rate id
			return is_array( $listed ) && count( $listed ) > 1 && in_array( $rate_id, array_map( 'strval', $listed ), true );
		}

		/**
		 * The 409 answers with the cart as already calculated — for the other delivery. Calculates it for the
		 * restored one and records the selection that results.
		 *
		 * @return void
		 */
		private static function recalculate_the_answered_cart(): void {

			$session = self::session();

			if ( null === $session ) {
				return;
			}

			WC()->cart->calculate_totals();

			self::hold_choices( self::with_the_shown_selection( self::held_choices(), (array) $session->get( 'chosen_shipping_methods' ) ) );
		}

		/**
		 * Why a submitted order must be refused, per package; empty to let it pass. Holds the choices lost in this
		 * request, selects a held rate that is offered again, and saves what the buyer is left looking at.
		 *
		 * @param array<int|string, mixed>      $choices the deliveries submitted (classic) or lost (block), per package key.
		 * @param array<int|string, mixed>|null $posted  the deliveries the order form posted; `null` on the block checkout.
		 * @return string[] `REASON_*` values keyed by package key.
		 */
		private static function refusal_reasons( array $choices, ?array $posted ): array {

			$session = self::session();

			if ( null === $session ) {
				return [];
			}

			$packages = (array) WC()->shipping()->get_packages();
			$held     = self::held_choices();
			$moved    = self::following_the_goods( $held, $packages );

			if ( $moved !== $held ) {
				$held = $moved;
				self::hold_choices( $held );
			}

			$chosen  = (array) $session->get( 'chosen_shipping_methods' );
			$reasons = [];

			foreach ( $choices as $key => $rate_id ) {

				if ( is_string( $rate_id ) && self::is_rate_of_any( $rate_id, self::$failed_rate_ids[ $key ] ?? [] ) && ! self::is_still_chosen( $key, $rate_id ) ) {
					// A choice already held stays: the substitute failing in its turn was never the buyer's pick.
					$held[ $key ]    = $held[ $key ] ?? [
						'rate'  => $rate_id,
						'shown' => '',
						'lines' => self::package_lines( $packages[ $key ] ?? [] ),
					];
					$reasons[ $key ] = self::REASON_FAILED;
				}
			}

			foreach ( $held as $key => $choice ) {

				if ( isset( $reasons[ $key ] ) || ! isset( $packages[ $key ] ) ) {
					continue;
				}

				if ( isset( $packages[ $key ]['rates'][ $choice['rate'] ] ) ) {

					$seen = null === $posted ? $choice['shown'] : ( $posted[ $key ] ?? null );

					if ( $seen === $choice['rate'] && ( $chosen[ $key ] ?? null ) === $choice['rate'] ) {
						continue;
					}

					$chosen[ $key ]  = $choice['rate'];
					$reasons[ $key ] = self::REASON_RESTORED;

				} else {
					$rates           = (array) ( $packages[ $key ]['rates'] ?? [] );
					$reasons[ $key ] = count( $rates ) > 1 ? self::REASON_UNAVAILABLE : self::REASON_NO_ALTERNATIVE;
				}
			}

			if ( [] === $reasons ) {
				return [];
			}

			if ( in_array( self::REASON_RESTORED, $reasons, true ) ) {
				$session->set( 'chosen_shipping_methods', $chosen );
			}

			self::hold_choices( self::with_the_shown_selection( $held, $chosen ) );

			return $reasons;
		}

		/**
		 * Records what the buyer is left looking at: the delivery selected for each held package.
		 *
		 * @param array<int|string, array{rate: string, shown: string, lines: string[]}> $held   the held choices.
		 * @param array<int|string, mixed>                                               $chosen the selected deliveries.
		 * @return array<int|string, array{rate: string, shown: string, lines: string[]}>
		 */
		private static function with_the_shown_selection( array $held, array $chosen ): array {

			foreach ( array_keys( $held ) as $key ) {
				$held[ $key ]['shown'] = (string) ( $chosen[ $key ] ?? '' );
			}

			return $held;
		}

		/**
		 * Moves each choice to the package its goods are in now. Package keys are positions: removing a parcel
		 * re-keys the others, and the next cart reuses them. A choice follows the goods it was lost for, to every
		 * package that holds any of them (one, normally; several if the goods have been split since), and is dropped
		 * when none is left. The goods, not WooCommerce's rate-cache hash, which changes as soon as a pickup choice
		 * is lost.
		 *
		 * @param array<int|string, array{rate: string, shown: string, lines: string[]}> $held     the held choices.
		 * @param array<int|string, mixed>                                               $packages the calculated packages.
		 * @return array<int|string, array{rate: string, shown: string, lines: string[]}>
		 */
		private static function following_the_goods( array $held, array $packages ): array {

			// Nothing calculated yet (the block cart validation of WooCommerce below 11.3): nothing to compare.
			if ( [] === $packages ) {
				return $held;
			}

			$followed = [];

			foreach ( $held as $key => $choice ) {

				// No goods recorded: keep the choice where it is.
				if ( [] === $choice['lines'] ) {
					$followed[ $key ] = $choice;

					continue;
				}

				$homes = [];

				foreach ( $packages as $package_key => $package ) {
					if ( [] !== array_intersect( $choice['lines'], self::package_lines( $package ) ) ) {
						$homes[] = $package_key;
					}
				}

				foreach ( $homes as $home ) {

					if ( isset( $followed[ $home ] ) ) {
						// two choices met in one package: the first stays, and both parcels' goods are its own
						$followed[ $home ]['lines'] = array_values( array_unique( array_merge( $followed[ $home ]['lines'], $choice['lines'] ) ) );

						continue;
					}

					// what the buyer sees in a package it was not held for is not known
					$followed[ $home ] = $home === $key ? $choice : array_merge( $choice, [ 'shown' => '' ] );
				}
			}

			return $followed;
		}

		/**
		 * The cart item keys of a package.
		 *
		 * @param mixed $package a shipping package.
		 * @return string[]
		 */
		private static function package_lines( $package ): array {
			return is_array( $package ) ? array_map( 'strval', array_keys( (array) ( $package['contents'] ?? [] ) ) ) : [];
		}

		/**
		 * The held choices of this customer.
		 *
		 * @return array<int|string, array{rate: string, shown: string, lines: string[]}>
		 */
		private static function held_choices(): array {

			$session = self::session();
			$held    = null === $session ? null : $session->get( self::HELD_SESSION_KEY );

			return is_array( $held ) ? $held : [];
		}

		/**
		 * Saves the held choices; none removes the session key.
		 *
		 * @param array<int|string, array{rate: string, shown: string, lines: string[]}> $held the held choices.
		 * @return void
		 */
		private static function hold_choices( array $held ): void {

			$session = self::session();

			if ( null !== $session ) {
				$session->set( self::HELD_SESSION_KEY, [] === $held ? null : $held );
			}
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
		 * @param string[] $reasons `REASON_*` values; the first of failed, restored, no alternative, unavailable
		 *                          present speaks.
		 * @return string
		 */
		private static function message( array $reasons ): string {

			if ( in_array( self::REASON_FAILED, $reasons, true ) ) {
				return __( 'The cost of the chosen delivery method could not be recalculated. Please check the delivery and payment methods and place the order again.', 'woodev-plugin-framework' );
			}

			if ( in_array( self::REASON_RESTORED, $reasons, true ) ) {
				return __( 'Your chosen delivery method is available again and has been selected. Please check the order and place it again.', 'woodev-plugin-framework' );
			}

			if ( in_array( self::REASON_NO_ALTERNATIVE, $reasons, true ) ) {
				return __( 'Your chosen delivery method is still unavailable, and there is no other one to choose. Please try again later, or remove all items from the cart and add them again.', 'woodev-plugin-framework' );
			}

			return __( 'Your chosen delivery method is still unavailable. To order with another delivery method, please choose it and place the order again.', 'woodev-plugin-framework' );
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
