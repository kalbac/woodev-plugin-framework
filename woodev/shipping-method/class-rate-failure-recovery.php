<?php
/**
 * Recovery after the buyer's delivery was lost while the rates were recalculated (#2121, #1825).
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
	 * THE LOST CHOICE IS HELD, SO REPEATING THE ORDER NEVER PLACES ANOTHER DELIVERY (#2126). One hold for the whole
	 * cart is kept in the session: the deliveries the buyer had chosen, the ones they were left with, the ones last
	 * put in front of them and the cart lines. While it is set:
	 * - the lost rate is offered again — a submit that does not carry it is refused, and the rate is selected
	 *   back (the classic page is reloaded, so it shows the selection; the block answer carries it in the cart);
	 * - it is still not offered — every submit is refused, however often it is repeated; nothing else, a coupon or
	 *   a removed parcel included, makes a delivery the buyer's pick.
	 * The hold ends when the buyer picks a delivery themselves (order form, cart page, block checkout or cart), when
	 * the lost deliveries are chosen again, when the cart is emptied or its last item removed, and once none of its
	 * lines is in the cart. There is no package identity in it: a pick on any package ends it.
	 *
	 * A CLASSIC SUBMIT NEVER SWAPS THE DELIVERY, WHATEVER THE CAUSE (#1825). When WooCommerce's recalculation for
	 * the posted address leaves another rate selected than the one submitted (the posted one, or the session's
	 * when the form posted none), the submit is refused and the lost choice held. Only where a framework carrier's
	 * rate is on either side: a swap between two foreign rates is not ours to judge. The refusal says the
	 * delivery changed, so unlike a failed carrier's hold THIS one is also ended by the next submit that posts a
	 * delivery other than the lost one, offered and selected — a lone rate included, which no pick on the form
	 * could express. Posting nothing, the lost rate or one not on offer is refused again. A carrier failure
	 * during the hold turns it into a failed carrier's one.
	 *
	 * SCOPE: THE GUARANTEE HOLDS FOR A CART OF ONE PACKAGE. No Woodev carrier splits a cart, so that is every
	 * Woodev shop; a third-party package splitter is not covered. Three gaps are known and left open
	 * (https://github.com/kalbac/woodev-plugin-framework/issues/2129): recovery looks at the packages the lost
	 * choice was made for, not at a package that appeared since, so such a package can go through with its
	 * substitute; a pick on one package ends the hold for all of them; and on the classic checkout a pick of the
	 * recovered rate is ignored after a package changed its key.
	 *
	 * ONLY A CHOICE BETWEEN RATES IS A PICK. A form posts its selection with every refresh, and WooCommerce renders
	 * a lone rate as a hidden input, so a posted value counts when other rates were listed beside it and it is
	 * not what the buyer already had in front of them. After a failed carrier a buyer left with a single rate
	 * cannot pick it: they wait for the lost one to return, or empty the cart. The refusal says so. A swapped
	 * delivery's hold also accepts the new one when the next classic submit posts it (see above).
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
		 * The session key of the cart's hold: `intended` (the deliveries the buyer had chosen, per package key),
		 * `snapshot` (the ones they were left with), `shown` (the ones last put in front of them: by a refusal, or
		 * by the classic order form), `lines` (the cart item keys of the cart), `swapped` (a recalculation, not a
		 * failed carrier, took the delivery).
		 */
		private const HELD_SESSION_KEY = 'woodev_shipping_lost_choices';

		/** A refusal reason: the recalculation swapped the submitted delivery. */
		private const REASON_CHANGED = 'changed';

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
		 * @var array<int|string, mixed> the selected deliveries before the classic submit recalculated them
		 */
		private static array $selection_before_submit = [];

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
			// before WooCommerce takes the posted address and method into the session
			add_action( 'woocommerce_checkout_process', [ self::class, 'note_submitted_selection' ], PHP_INT_MIN );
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
		 * Records the deliveries selected before the classic submit recalculates them: the buyer's choice
		 * where the form posts none.
		 *
		 * @internal Hooked on `woocommerce_checkout_process`; not for direct calls.
		 *
		 * @since 2.1.37
		 *
		 * @return void
		 */
		public static function note_submitted_selection(): void {
			$session = self::session();

			self::$selection_before_submit = null === $session ? [] : (array) $session->get( 'chosen_shipping_methods' );
		}

		/**
		 * Refuses a classic checkout whose delivery was replaced by the recalculation, could not be
		 * recalculated, or was lost that way and is not the one being ordered ({@see self::refusal()}), and has the order form brought up to date.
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

			$posted = (array) ( $data['shipping_method'] ?? [] );

			self::end_a_swap_hold_when_the_new_delivery_is_submitted( $posted );

			$submitted = self::submitted_choices( $posted );
			$reason    = self::refusal( $submitted, $submitted );

			if ( null === $reason ) {
				return;
			}

			// WooCommerce's «Invalid payment method» follows from the lost delivery: say what happened instead.
			$errors->remove( 'payment' );
			$errors->add( self::ERROR_CODE, self::message( $reason ) );

			// A restored choice reloads the page: a refresh would post the old selection back over it.
			$session->set( self::REASON_RESTORED === $reason ? 'reload_checkout' : 'refresh_totals', true );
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
		 * Ends the hold when the classic order form changed a delivery: it posted one of several listed rates that
		 * is neither one the buyer had lost (a form not refreshed since the failure), nor the selected one, nor the
		 * one the form was already showing.
		 *
		 * @internal Hooked on `woocommerce_checkout_update_order_review`; not for direct calls.
		 *
		 * @since 2.1.33
		 *
		 * @return void
		 */
		public static function note_classic_choice(): void {
			self::end_the_hold_when_a_delivery_is_picked( true );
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
				self::end_the_hold_when_a_delivery_is_picked( false );
			}
		}

		/**
		 * Ends the hold when another rate was selected on the block checkout or cart.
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

			$hold    = self::held();
			$session = self::session();

			if ( null === $hold || null === $session || ! is_string( $rate_id ) ) {
				return;
			}

			$chosen = (array) $session->get( 'chosen_shipping_methods' );
			$listed = (array) $session->get( 'previous_shipping_methods' );

			// What stood selected before the request — a coupon may have moved it since the buyer was refused;
			// the hold's own snapshot is only the answer when the route did not tell us.
			$before = null === self::$selection_before ? $hold['shown'] : self::$selection_before;

			foreach ( null === $package_id ? array_keys( $chosen ) : [ $package_id ] as $key ) {

				// WooCommerce ignores a rate it did not list: only a selection that took effect counts.
				if ( ( $chosen[ $key ] ?? null ) === $rate_id
					&& $rate_id !== ( $before[ $key ] ?? null )
					&& self::is_one_of_several( $rate_id, $listed[ $key ] ?? [] )
				) {
					self::hold( null );

					return;
				}
			}
		}

		/**
		 * Records what the classic order form now shows.
		 *
		 * @internal Hooked on `woocommerce_review_order_after_shipping`; not for direct calls.
		 *
		 * @since 2.1.33
		 *
		 * @return void
		 */
		public static function note_rendered_choices(): void {

			$hold = self::held();

			if ( null !== $hold ) {
				$hold['shown'] = self::selection( (array) WC()->shipping()->get_packages() );

				self::hold( $hold );
			}
		}

		/**
		 * Ends the hold.
		 *
		 * @internal Hooked on `woocommerce_cart_emptied`; not for direct calls.
		 *
		 * @since 2.1.33
		 *
		 * @return void
		 */
		public static function forget_held_choices(): void {
			self::hold( null );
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
			self::$block_order             = false;
			self::$selection_before        = null;
			self::$selection_before_submit = [];
		}

		/**
		 * The deliveries a classic submit asks for: the posted ones, and the ones selected before it for
		 * the packages the form posted nothing for.
		 *
		 * @param array<int|string, mixed> $posted the posted deliveries, per package key.
		 * @return array<int|string, mixed>
		 */
		private static function submitted_choices( array $posted ): array {
			return array_replace(
				self::$selection_before_submit,
				array_filter(
					$posted,
					static function ( $rate_id ): bool {
						return is_string( $rate_id ) && '' !== $rate_id;
					}
				)
			);
		}

		/**
		 * The submitted deliveries the recalculation swapped for another offered rate, where a framework
		 * carrier is on either side. A package left with no rate at all is WooCommerce's own refusal.
		 *
		 * @param array<int|string, mixed>  $submitted the deliveries asked for, per package key.
		 * @param array<int|string, mixed>  $packages  the calculated packages.
		 * @param array<int|string, string> $chosen    the selected deliveries.
		 * @return array<int|string, string>
		 */
		private static function replaced_choices( array $submitted, array $packages, array $chosen ): array {

			$replaced = [];

			foreach ( $submitted as $key => $rate_id ) {
				$now = $chosen[ $key ] ?? '';

				if ( ! is_string( $rate_id ) || '' === $rate_id || $now === $rate_id || ! isset( $packages[ $key ]['rates'][ $now ] ) ) {
					continue;
				}

				if ( Shipping_Plugin::is_carrier_rate( $rate_id ) || Shipping_Plugin::is_carrier_rate( $now ) ) {
					$replaced[ $key ] = $rate_id;
				}
			}

			return $replaced;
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
			$reason = self::refusal( self::$lost_choices, null );

			if ( null === $reason ) {
				return null;
			}

			self::$block_order = false;

			if ( self::REASON_RESTORED === $reason ) {
				self::recalculate_the_answered_cart();
			}

			return self::message( $reason );
		}

		/**
		 * Ends the hold when the posted classic form picked a delivery, before WooCommerce stores it.
		 *
		 * @param bool $on_order_form whether the order form posted: what it last rendered is no pick either.
		 * @return void
		 */
		private static function end_the_hold_when_a_delivery_is_picked( bool $on_order_form ): void {

			$hold    = self::held();
			$session = self::session();

			if ( null === $hold || null === $session ) {
				return;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the caller's hook: WooCommerce's own check, or ours.
			$posted = isset( $_POST['shipping_method'] ) ? (array) wc_clean( wp_unslash( $_POST['shipping_method'] ) ) : [];
			$chosen = (array) $session->get( 'chosen_shipping_methods' );
			$listed = (array) $session->get( 'previous_shipping_methods' );

			foreach ( $posted as $key => $pick ) {

				if ( ! is_string( $pick )
					|| in_array( $pick, $hold['intended'], true )
					|| $pick === ( $chosen[ $key ] ?? null )
					|| ( $on_order_form && $pick === ( $hold['shown'][ $key ] ?? null ) )
					|| ! self::is_one_of_several( $pick, $listed[ $key ] ?? [] )
				) {
					continue;
				}

				self::hold( null );

				return;
			}
		}

		/**
		 * Ends the hold of a swapped delivery when the classic submit posts, for every package that lost one,
		 * another delivery that is offered and selected: the buyer was told it changed and orders it knowingly.
		 *
		 * @param array<int|string, mixed> $posted the posted deliveries, per package key.
		 * @return void
		 */
		private static function end_a_swap_hold_when_the_new_delivery_is_submitted( array $posted ): void {

			$hold = self::held();

			if ( null === $hold || ! $hold['swapped'] ) {
				return;
			}

			$packages = (array) WC()->shipping()->get_packages();
			$chosen   = self::selection( $packages );
			$lost     = array_diff_assoc( $hold['intended'], $hold['snapshot'] );

			foreach ( $lost as $key => $lost_rate ) {
				$pick = $posted[ $key ] ?? '';

				if ( $pick === $lost_rate || ( $chosen[ $key ] ?? null ) !== $pick || ! isset( $packages[ $key ]['rates'][ $pick ] ) ) {
					return;
				}
			}

			if ( [] !== $lost ) {
				self::hold( null );
			}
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

			WC()->cart->calculate_totals();
			self::note_rendered_choices();
		}

		/**
		 * Why a submitted order must be refused, or `null` to let it pass. Holds the deliveries lost in this request
		 * (to a failed carrier, or on the classic checkout to any swap), selects back the held ones that are offered again, and saves what the buyer is left looking at.
		 *
		 * @param array<int|string, mixed>      $choices the deliveries submitted (classic) or lost (block), per package key.
		 * @param array<int|string, mixed>|null $posted  the deliveries the order form asks for; `null` on the block checkout.
		 * @return string|null a `REASON_*` value.
		 */
		private static function refusal( array $choices, ?array $posted ): ?string {

			$session  = self::session();
			$packages = null === $session ? [] : (array) WC()->shipping()->get_packages();

			// Nothing calculated yet (the block cart validation of WooCommerce below 11.3): nothing to compare.
			if ( [] === $packages ) {
				return null;
			}

			$chosen = self::selection( $packages );
			$lines  = self::cart_lines( $packages );
			$hold   = self::held();

			// Another purchase: none of the goods the choice was lost for is in the cart any more.
			if ( null !== $hold && [] !== $hold['lines'] && [] === array_intersect( $hold['lines'], $lines ) ) {
				$hold = null;
				self::hold( null );
			}

			$lost = [];

			foreach ( $choices as $key => $rate_id ) {
				if ( is_string( $rate_id ) && self::is_rate_of_any( $rate_id, self::$failed_rate_ids[ $key ] ?? [] ) && ! self::is_still_chosen( $key, $rate_id ) ) {
					$lost[ $key ] = $rate_id;
				}
			}

			if ( [] !== $lost ) {
				// A failed carrier's hold is the stricter one: it takes over from a swapped delivery's.
				if ( null !== $hold && $hold['swapped'] ) {
					$hold = null;
				}

				// A hold already set stays: the substitute failing in its turn was never the buyer's pick.
				$hold          = $hold ?? [
					'intended' => array_replace( $chosen, $lost ),
					'snapshot' => $chosen,
					'lines'    => $lines,
					'swapped'  => false,
				];
				$hold['shown'] = $chosen;

				self::hold( $hold );

				return self::REASON_FAILED;
			}

			// The block order submits no delivery of its own to compare with: only a failed carrier counts there.
			$replaced = null === $posted ? [] : self::replaced_choices( $posted, $packages, $chosen );

			if ( [] !== $replaced && null === $hold ) {
				$hold = [
					'intended' => array_replace( $chosen, $replaced ),
					'snapshot' => $chosen,
					'lines'    => $lines,
					'swapped'  => true,
				];
			}

			if ( null === $hold ) {
				return null;
			}

			$screen = null === $posted ? $hold['shown'] : $posted;

			if ( self::covers( $chosen, $hold['intended'] ) ) {

				// The lost deliveries are chosen again — and are what the buyer sees: the hold has done its work.
				if ( self::covers( $screen, $hold['intended'] ) ) {
					self::hold( null );

					return null;
				}

				$reason = self::REASON_RESTORED;

			} else {
				$restored = self::restore( $hold, $packages, $chosen, $lines );

				if ( null !== $restored ) {
					$chosen = $restored;
					$session->set( 'chosen_shipping_methods', array_replace( (array) $session->get( 'chosen_shipping_methods' ), $restored ) );
					$reason = self::REASON_RESTORED;
				} elseif ( $hold['swapped'] ) {
					$reason = self::REASON_CHANGED;
				} else {
					$reason = self::has_alternative( $packages ) ? self::REASON_UNAVAILABLE : self::REASON_NO_ALTERNATIVE;
				}
			}

			$hold['shown'] = $chosen;
			self::hold( $hold );

			return $reason;
		}

		/**
		 * The deliveries selected for the packages: strings, one per package key.
		 *
		 * @param array<int|string, mixed> $packages the calculated packages.
		 * @return array<int|string, string>
		 */
		private static function selection( array $packages ): array {

			$session = self::session();
			$chosen  = null === $session ? [] : (array) $session->get( 'chosen_shipping_methods' );

			if ( [] !== $packages ) {
				$chosen = array_intersect_key( $chosen, $packages );
			}

			return array_map(
				static function ( $rate_id ): string {
					return is_scalar( $rate_id ) ? (string) $rate_id : '';
				},
				$chosen
			);
		}

		/**
		 * Whether `$selection` has, for every package of `$wanted`, that very delivery.
		 *
		 * @param array<int|string, mixed> $selection the deliveries to look at.
		 * @param array<int|string, mixed> $wanted    the deliveries asked for.
		 * @return bool
		 */
		private static function covers( array $selection, array $wanted ): bool {

			foreach ( $wanted as $key => $rate_id ) {
				if ( (string) ( $selection[ $key ] ?? '' ) !== (string) $rate_id ) {
					return false;
				}
			}

			return true;
		}

		/**
		 * Selects back, where they are offered again, the deliveries the buyer lost — only while the cart is as it
		 * was: with other packages or goods the positions mean something else.
		 *
		 * @param array<string, array<int|string, string>|string[]> $hold     the hold.
		 * @param array<int|string, mixed>                          $packages the calculated packages.
		 * @param array<int|string, string>                         $chosen   the selected deliveries.
		 * @param string[]                                          $lines    the cart item keys.
		 * @return array<int|string, string>|null the selection after it, `null` when nothing was selected back.
		 */
		private static function restore( array $hold, array $packages, array $chosen, array $lines ): ?array {

			$keys = array_map( 'strval', array_keys( $packages ) );
			$was  = array_map( 'strval', array_keys( $hold['snapshot'] ) );

			sort( $keys );
			sort( $was );

			if ( $keys !== $was || [] !== array_diff( $lines, $hold['lines'] ) || [] !== array_diff( $hold['lines'], $lines ) ) {
				return null;
			}

			$restored = false;

			foreach ( $hold['intended'] as $key => $rate_id ) {

				if ( ( $hold['snapshot'][ $key ] ?? null ) === $rate_id || ( $chosen[ $key ] ?? null ) === $rate_id || ! isset( $packages[ $key ]['rates'][ $rate_id ] ) ) {
					continue;
				}

				$chosen[ $key ] = $rate_id;
				$restored       = true;
			}

			return $restored ? $chosen : null;
		}

		/**
		 * Whether any package offers two rates or more: only then can the buyer choose anything.
		 *
		 * @param array<int|string, mixed> $packages the calculated packages.
		 * @return bool
		 */
		private static function has_alternative( array $packages ): bool {

			foreach ( $packages as $package ) {
				if ( is_array( $package ) && count( (array) ( $package['rates'] ?? [] ) ) > 1 ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * The cart item keys in the packages.
		 *
		 * @param array<int|string, mixed> $packages the calculated packages.
		 * @return string[]
		 */
		private static function cart_lines( array $packages ): array {

			$lines = [];

			foreach ( $packages as $package ) {
				$lines = array_merge( $lines, self::package_lines( $package ) );
			}

			return array_values( array_unique( $lines ) );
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
		 * The cart's hold, `null` when there is none.
		 *
		 * @return array{intended: array<int|string, string>, snapshot: array<int|string, string>, shown: array<int|string, string>, lines: string[], swapped: bool}|null
		 */
		private static function held(): ?array {

			$session = self::session();
			$hold    = null === $session ? null : $session->get( self::HELD_SESSION_KEY );

			return is_array( $hold ) && is_array( $hold['intended'] ?? null ) ? $hold + [
				'snapshot' => [],
				'shown'    => [],
				'lines'    => [],
				'swapped'  => false,
			] : null;
		}

		/**
		 * Saves the cart's hold; `null` removes it.
		 *
		 * @param array<string, mixed>|null $hold the hold.
		 * @return void
		 */
		private static function hold( ?array $hold ): void {

			$session = self::session();

			if ( null !== $session ) {
				$session->set( self::HELD_SESSION_KEY, $hold );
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
		 * @param string $reason a `REASON_*` value.
		 * @return string
		 */
		private static function message( string $reason ): string {

			if ( self::REASON_FAILED === $reason ) {
				return __( 'The cost of the chosen delivery method could not be recalculated. Please check the delivery and payment methods and place the order again.', 'woodev-plugin-framework' );
			}

			if ( self::REASON_CHANGED === $reason ) {
				return __( 'Your chosen delivery method is no longer the one selected for this order. Please check the delivery and payment methods and place the order again.', 'woodev-plugin-framework' );
			}

			if ( self::REASON_RESTORED === $reason ) {
				return __( 'Your chosen delivery method is available again and has been selected. Please check the order and place it again.', 'woodev-plugin-framework' );
			}

			if ( self::REASON_NO_ALTERNATIVE === $reason ) {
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
