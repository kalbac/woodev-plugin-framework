<?php
/**
 * Woodev Checkout Field Policy
 *
 * Store-level singleton that turns the «Поля» settings (Task 5's
 * {@see Checkout_Field_Settings}) into real WooCommerce checkout behaviour (issue #362,
 * design §4.3). ONE policy object, TWO instruments:
 *
 *  - `woocommerce_get_country_locale` (Instrument A) — reaches BOTH the classic and the
 *    block checkout (measured on WC 11.0.1: `CartCheckoutUtils::get_country_data()` maps
 *    the locale entry's `priority` to the client's `index`, and treats `hidden` as
 *    `required=false` + not rendered). {@see self::locale_contribution()} contributes
 *    per-field `priority`/`hidden`/`required` for every shipping country of the store.
 *  - `woocommerce_checkout_fields` (Instrument B) — the classic checkout ONLY, by
 *    construction (`CheckoutFields::get_core_fields()` hard-codes the core address
 *    fields on the block checkout — gotcha
 *    `block-checkout-reads-country-locale-not-checkout-fields`).
 *    {@see self::checkout_fields_contribution()} `unset()`s a field the merchant chose
 *    to REMOVE from both the `billing` and `shipping` sections, so it leaves the DOM
 *    entirely and its value never reaches the order.
 *
 * Removal is never done in JS; hiding is never done by unsetting (T1/T2). Both filters
 * run at {@see self::LATE} — "after everyone who has an opinion" (T4) — so WooCommerce's
 * own defaults and any third-party field-manager plugin have already had their say by
 * the time this policy runs, and Task 7's settlement-invariant RESTORATION (which
 * extends this same class rather than duplicating it) can still see a later hook if it
 * ever needs one.
 *
 * `address_field=hide_for_pickup`, `postcode_field=hide_for_pickup` and
 * `country_field=hide` are classic-only, JS-driven (Task 9's `checkout-field-classic.js`)
 * for VISIBILITY — {@see \Woodev\Framework\Shipping\Checkout\Checkout_Config} publishes
 * their effective values to the browser, and the browser alone decides whether the row
 * renders. This class does not touch that.
 *
 * `required` is a different story (2.0.2, issue #362 pickup-required-relaxation fix,
 * gotcha `js-hidden-checkout-field-is-still-required-server-side`): a CSS-hidden row
 * still posts its (empty) value, and `WC_Checkout::validate_posted_data()` validates
 * PRESENCE, not visibility — it never consults the DOM. Left alone, a customer whose
 * `hide_for_pickup` row the browser hid gets rejected on a field they cannot see and
 * cannot fill. So {@see self::checkout_fields_contribution()} ALSO relaxes
 * `address_field`/`postcode_field`'s `required` flag — never `unset()` (T1/T2: the value
 * must keep posting so `pickup-mount.js`'s address-replacement can still fill it) — the
 * exact same instant the browser would have hidden the row: a pickup shipping method
 * currently chosen. That "currently chosen" state is resolved server-side by
 * {@see self::pickup_method_chosen()} — `WC()->session`'s `chosen_shipping_methods`,
 * with THIS submit's posted `shipping_method` merged over it (POST wins). The session
 * alone is NOT enough: `WC_Checkout::process_checkout()` calls `get_posted_data()` —
 * which is where our LATE `woocommerce_checkout_fields` filter actually fires, on its
 * first-and-only application this request — BEFORE `update_session()` writes this
 * submit's choice into the session, so the session can still be one submit stale (Codex
 * P0 follow-up; full evidence in {@see self::merge_chosen_shipping_methods()}'s own
 * docblock).
 *
 * @since 2.0.2
 * @package Woodev\Framework\Shipping\Checkout
 */

namespace Woodev\Framework\Shipping\Checkout;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
} // Exit if accessed directly

if ( ! class_exists( '\\Woodev\\Framework\\Shipping\\Checkout\\Checkout_Field_Policy' ) ) :

	/**
	 * Store-level singleton applying the «Поля» policy to the real WooCommerce checkout.
	 *
	 * @since 2.0.2
	 */
	final class Checkout_Field_Policy {

		/**
		 * Filter priority both instruments run at — "after everyone who has an opinion"
		 * (T4): after WooCommerce's own defaults and after a typical third-party
		 * field-manager plugin, while still leaving `PHP_INT_MAX - 10` of headroom below
		 * `PHP_INT_MAX` for Task 7's invariant-restoration hook to run even later if it
		 * ever needs to. The exact number is arbitrary; the ordering rule it encodes is
		 * not.
		 *
		 * @since 2.0.2
		 * @var int
		 */
		const LATE = PHP_INT_MAX - 10;

		/**
		 * Option name persisting the last non-empty settlement-invariant override
		 * report (S8) across requests: {@see self::restore_invariants()} observes it
		 * on a FRONTEND checkout render, but {@see \Woodev\Framework\Shipping\Checkout\Checkout_Field_Settings::get_section_note()}
		 * reads it from a completely different (wp-admin) request — so it must be
		 * persisted somewhere. A plain option, not a transient: {@see self::persist_overrides()}
		 * actively `delete_option()`s it the moment a checkout render finds nothing
		 * left to restore, which clears a stale note on the VERY NEXT observation
		 * rather than waiting out a transient's expiry — a stale note accusing a
		 * plugin that has since been deactivated is worse than no note at all.
		 *
		 * @since 2.0.2
		 * @var string
		 */
		const OPTION_LAST_OVERRIDES = 'woodev_checkout_fields_last_overrides';

		/**
		 * Row classes a field editor leaves on a field the merchant made optional. Only measured
		 * markers are listed: `thwcfd-optional` is Checkout Field Editor 2.2.2 with its
		 * «required» override on (issue #2182).
		 *
		 * @since 2.1.40
		 * @var string[]
		 */
		private const OPTIONAL_MARK_CLASSES = [ 'thwcfd-optional' ];

		/**
		 * @var self|null
		 */
		private static $instance = null;

		/**
		 * The live «Поля» settings handler {@see self::register()} was last given.
		 *
		 * @var Checkout_Field_Settings|null
		 */
		private $settings = null;

		/**
		 * The `effective()` map for all five owned settings, computed once per request
		 * (design intent: the two filter callbacks below must never see two different
		 * answers within the same request). Reset whenever {@see self::register()} is
		 * called with a (possibly new) settings handler.
		 *
		 * @var array<string, bool|string>|null
		 */
		private $effective_cache = null;

		/**
		 * Whether the two filters have already been added.
		 *
		 * @var bool
		 */
		private $hooked = false;

		/**
		 * The settlement-invariant overrides {@see self::restore_invariants()} recorded
		 * on its most recent call — reset at the START of every call, never
		 * accumulated across repeat filter applications within the same request.
		 *
		 * @since 2.0.2
		 * @var array<int, array{field: string, section: string, what: string}>
		 */
		private $overrides = [];

		/**
		 * Returns the singleton instance.
		 *
		 * @since 2.0.2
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
		 * Resets all state. Test-only — same shape as
		 * {@see \Woodev\Framework\Shipping\Settings\Shipping_Settings_Tab::reset_for_tests()},
		 * including its `remove_filter()` half: `self::$instance = null` alone discards
		 * the PHP-level singleton reference but leaves any `add_filter()` call the OLD
		 * instance made intact in WordPress's own hook table (`add_filter()`/
		 * `remove_filter()` match by object identity, not by class), so a lingering
		 * registration would keep firing against the discarded instance on every later
		 * `apply_filters()` call in the same test process.
		 *
		 * @internal
		 *
		 * @since 2.0.2
		 *
		 * @return void
		 */
		public static function reset_for_tests(): void {
			self::remove_hooked_instances( 'woocommerce_get_country_locale', self::class, 'filter_country_locale' );
			self::remove_hooked_instances( 'woocommerce_checkout_fields', self::class, 'filter_checkout_fields' );

			self::$instance = null;
		}

		/**
		 * Removes every `$class::$method` callback registered on `$hook`, whichever
		 * instance registered it. A no-op outside a full WordPress runtime (unit tests
		 * run on Brain Monkey, where `$wp_filter` does not exist).
		 *
		 * @internal
		 *
		 * @since 2.0.2
		 *
		 * @param string $hook   hook name to scrub.
		 * @param string $class  fully-qualified class whose callbacks should be removed.
		 * @param string $method method name to match.
		 *
		 * @return void
		 */
		private static function remove_hooked_instances( string $hook, string $class, string $method ): void {
			$hooks = $GLOBALS['wp_filter'] ?? [];

			if ( ! isset( $hooks[ $hook ] ) || ! is_object( $hooks[ $hook ] ) || ! isset( $hooks[ $hook ]->callbacks ) ) {
				return;
			}

			foreach ( $hooks[ $hook ]->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'] ?? null;

					if ( ! is_array( $function ) || 2 !== count( $function ) ) {
						continue;
					}

					if ( $function[0] instanceof $class && $method === $function[1] ) {
						remove_filter( $hook, $function, $priority );
					}
				}
			}
		}

		/**
		 * Boots the policy against the given settings handler and hooks the two
		 * instruments — exactly once. Called from
		 * {@see \Woodev\Framework\Shipping\Settings\Shipping_Settings_Tab::register()},
		 * which runs on every request (including admin and REST, `init` priority 25);
		 * harmless — the callbacks below are cheap, and re-registration is guarded so a
		 * double call never double-adds the filters.
		 *
		 * @since 2.0.2
		 *
		 * @param Checkout_Field_Settings $settings the live «Поля» settings handler — always
		 *                                           {@see \Woodev\Framework\Shipping\Settings\Shipping_Settings_Tab::get_field_settings()},
		 *                                           never a fresh instance (its availability
		 *                                           rules must not be computed twice with
		 *                                           different answers).
		 *
		 * @return void
		 */
		public function register( Checkout_Field_Settings $settings ): void {
			$this->settings        = $settings;
			$this->effective_cache = null;

			if ( $this->hooked ) {
				return;
			}
			$this->hooked = true;

			add_filter( 'woocommerce_get_country_locale', [ $this, 'filter_country_locale' ], self::LATE );
			add_filter( 'woocommerce_checkout_fields', [ $this, 'filter_checkout_fields' ], self::LATE );
		}

		/**
		 * `woocommerce_get_country_locale` callback (Instrument A) — reaches both the
		 * classic and the block checkout.
		 *
		 * @internal bound at {@see self::LATE} by {@see self::register()}.
		 *
		 * @since 2.0.2
		 *
		 * @param mixed $locale the locale array WooCommerce/third-party plugins built so far.
		 *
		 * @return array<string, array<string, array<string, mixed>>>
		 */
		public function filter_country_locale( $locale ): array {
			$countries = $this->shipping_countries();
			$locale    = $this->seed_base_country( (array) $locale, $countries );

			return self::locale_contribution(
				$this->effective(),
				$this->inherit_hidden_fields( $locale, $countries ),
				$countries,
				Checkout_Config::cart_needs_shipping()
			);
		}

		/**
		 * Starts the shop base country's locale entry from the default locale, when the country has
		 * none yet and the policy is about to create one.
		 *
		 * `WC_Countries::get_country_locale()` copies `locale['default']` into the base country only
		 * when that country has no entry — and this filter runs before the copy. An entry built from
		 * nothing would drop whatever another plugin put into the default locale: a field editor's
		 * «hidden and optional» turned into «hidden but required», and the block checkout could not
		 * place the order (#2180).
		 *
		 * @since 2.1.40
		 *
		 * @param array<string, array<string, array<string, mixed>>> $locale             the locale array so far.
		 * @param string[]                                           $shipping_countries every shipping country of the store.
		 *
		 * @return array<string, array<string, array<string, mixed>>>
		 */
		private function seed_base_country( array $locale, array $shipping_countries ): array {
			if ( [] === $shipping_countries ) {
				return $locale;
			}

			$base_country = WC()->countries->get_base_country();

			if ( isset( $locale[ $base_country ] ) || ! in_array( $base_country, $shipping_countries, true ) ) {
				return $locale;
			}

			$locale[ $base_country ] = $this->default_locale();

			return $locale;
		}

		/**
		 * The default locale, as `WC_Countries::get_country_locale()` is about to build it.
		 *
		 * @since 2.1.40
		 *
		 * @return array<string, array<string, mixed>>
		 */
		private function default_locale(): array {
			// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- WooCommerce's own filter, applied the way WC_Countries::get_country_locale() applies it.
			return (array) apply_filters( 'woocommerce_get_country_locale_default', WC()->countries->get_default_address_fields() );
		}

		/**
		 * Repeats a region or postcode the default locale has hidden and optional in the entry of
		 * every shipping country.
		 *
		 * The block checkout fills what a country's entry leaves out from its own default fields,
		 * where a field editor can have left the same field hidden but required: a buyer outside the
		 * base country could not place the order (#2218). A country whose entry shows the field
		 * (`hidden` false) keeps its own rules.
		 *
		 * @since 2.1.40
		 *
		 * @param array<string, array<string, array<string, mixed>>> $locale             the locale array so far.
		 * @param string[]                                           $shipping_countries every shipping country of the store.
		 *
		 * @return array<string, array<string, array<string, mixed>>>
		 */
		private function inherit_hidden_fields( array $locale, array $shipping_countries ): array {
			if ( [] === $shipping_countries ) {
				return $locale;
			}

			$hidden_fields = self::hidden_optional_fields( $this->default_locale(), [ 'state', 'postcode' ] );

			foreach ( $shipping_countries as $country ) {
				foreach ( $hidden_fields as $field ) {
					if ( false === ( $locale[ $country ][ $field ]['hidden'] ?? null ) ) {
						continue;
					}

					$locale[ $country ][ $field ]['hidden']   = true;
					$locale[ $country ][ $field ]['required'] = false;
				}
			}

			return $locale;
		}

		/**
		 * Which of the given fields a locale entry has both hidden and optional.
		 *
		 * @since 2.1.40
		 *
		 * @param array<string, array<string, mixed>> $entry  one locale entry.
		 * @param string[]                            $fields field keys to look at.
		 *
		 * @return string[]
		 */
		private static function hidden_optional_fields( array $entry, array $fields ): array {
			return array_values(
				array_filter(
					$fields,
					static function ( string $field ) use ( $entry ): bool {
						return ! empty( $entry[ $field ]['hidden'] ) && empty( $entry[ $field ]['required'] );
					}
				)
			);
		}

		/**
		 * `woocommerce_checkout_fields` callback (Instrument B) — classic checkout only,
		 * by construction (the block checkout never reads this filter). Also runs
		 * Task 7's settlement-invariant RESTORATION (S8) AFTER this policy's own
		 * contribution, so it sees the final `city`/`billing_city`/`shipping_city`
		 * state a third-party field-manager plugin left behind and restores exactly
		 * what that plugin removed or relaxed — see {@see self::restore_invariants()}.
		 *
		 * @internal bound at {@see self::LATE} by {@see self::register()}.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Restores the settlement-field invariants and persists the
		 *              override report (Task 7, issue #362, design S8).
		 *
		 * @param mixed $fields the checkout fields array WooCommerce/third-party plugins built so far.
		 *
		 * @return array<string, array<string, array<string, mixed>>>
		 */
		public function filter_checkout_fields( $fields ): array {
			$fields = self::checkout_fields_contribution( $this->effective(), (array) $fields, $this->pickup_method_chosen() );

			/**
			 * Filters whether {@see self::restore_invariants()} should run on this
			 * request. A legitimate escape hatch for a carrier plugin whose own field
			 * manager deliberately needs `city` non-required for a specific flow (e.g.
			 * a cash/self-pickup order) — the framework's own default is always to
			 * restore. Never a new SETTING (design's standing rule): a filter only a
			 * developer can reach, not a merchant-facing control.
			 *
			 * @since 2.0.2
			 *
			 * @param bool                                                 $restore whether to restore the settlement invariants.
			 * @param array<string, array<string, array<string, mixed>>> $fields  the checkout fields array so far (after this policy's own contribution).
			 */
			// A cart with nothing to ship has no settlement to restore: the site's own field setup stands (#1664).
			if ( Checkout_Config::cart_needs_shipping() && apply_filters( 'woodev_checkout_field_policy_restore_invariants', true, $fields ) ) {
				$fields = $this->restore_invariants( $fields, $this->default_address_fields() );

				$this->persist_overrides();
			}

			return $fields;
		}

		/**
		 * The `effective()` value of all five owned settings, computed once per request
		 * and cached — see {@see self::$effective_cache}'s own docblock.
		 *
		 * @since 2.0.2
		 *
		 * @return array<string, bool|string>
		 */
		private function effective(): array {
			if ( null === $this->effective_cache ) {
				$values = [];

				if ( null !== $this->settings ) {
					foreach ( $this->settings->get_owned_setting_ids() as $id ) {
						$values[ $id ] = $this->settings->effective( $id );
					}
				}

				$this->effective_cache = $values;
			}

			return $this->effective_cache;
		}

		/**
		 * The store's shipping countries (S5 — the preset/removal rules apply to ALL of
		 * them, not a fixed CIS list and not "countries the location layer serves").
		 * Guarded for the unit suite (no `WC()` there): returns `[]`, which makes
		 * {@see self::locale_contribution()} a no-op — an unconfigured store gets no
		 * contribution, matching S5's own "if that list is empty, the preset contributes
		 * nothing" clause.
		 *
		 * Card #147 audit: not reachable as a live REST/GET degradation — see
		 * {@see \Woodev\Framework\Shipping\Checkout\Checkout_Handler::wc_country_codes()}'s
		 * own docblock for the proof that `WC()->countries` is set unconditionally in
		 * `WooCommerce::init()`, independent of request type. This guard only fires
		 * when WooCommerce itself is inactive.
		 *
		 * @since 2.0.2
		 *
		 * @return string[]
		 */
		private function shipping_countries(): array {
			if ( ! function_exists( 'WC' ) || ! WC()->countries ) {
				return [];
			}

			return array_keys( WC()->countries->get_shipping_countries() );
		}

		/**
		 * Whether ANY currently-chosen shipping package names a pickup method — the
		 * server-side reading of the same state `checkout-field-classic.js` reacts to in
		 * the browser (2.0.2, issue #362 pickup-required-relaxation fix).
		 *
		 * Reads `WC()->session`'s `chosen_shipping_methods` AND the posted
		 * `shipping_method`, merged via {@see self::merge_chosen_shipping_methods()} with
		 * POST WINNING — never the session alone (Codex P0 follow-up: see that method's
		 * own docblock for the verified `WC_Checkout::process_checkout()` call order this
		 * is built on). The session still has to be read, and still has to be the sole
		 * answer on a plain page render — WooCommerce writes it on every
		 * `update_order_review` AJAX call, and there is no POST at all outside a checkout
		 * submit.
		 *
		 * `WC()->session` is read via `??` rather than the codebase's usual
		 * `! WC()->session` guard: on the REAL `WooCommerce` object `session` is a declared
		 * property (always safe either way), but this method must also tolerate a partial
		 * test double that does not declare it at all, without emitting a warning
		 * `failOnWarning` would turn into a test failure.
		 *
		 * Guarded for the unit suite / no session, mirroring {@see self::shipping_countries()}
		 * and {@see Checkout_Config::pickup_method_ids()}: returns `false` whenever WooCommerce,
		 * its session, or a pickup method list isn't available — the safe direction, since this
		 * value only ever RELAXES `required` (see {@see self::checkout_fields_contribution()}).
		 *
		 * Card #147 audit: unlike `WC()->countries`, `WC()->session` genuinely IS
		 * request-gated — `WooCommerce::init()` only starts it (via `wc_load_cart()`)
		 * `if ( $this->is_request( 'frontend' ) )`, excluding every REST request (gotcha
		 * `the-integration-suite-has-a-wc-session-a-rest-request-does-not`). But this
		 * method's only caller, {@see self::filter_checkout_fields()}, is hooked on
		 * `woocommerce_checkout_fields`, which this project's own rig measurement
		 * (gotcha `block-checkout-reads-country-locale-not-checkout-fields`) proved the
		 * block/Store-API checkout never applies — classic checkout only, always inside
		 * `is_request( 'frontend' )`, where the session is already up. And even were it
		 * ever reached without a session, the degradation direction is the SAFE one
		 * documented above (`false` = fields stay required), not the "unknown read as
		 * allowed" shape this card exists to catch.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Merges the posted `shipping_method` over the session instead of
		 *              trusting the session alone (Codex P0 follow-up, issue #362).
		 *
		 * @return bool
		 */
		private function pickup_method_chosen(): bool {
			if ( ! function_exists( 'WC' ) ) {
				return false;
			}

			$session = WC()->session ?? null;

			if ( ! $session ) {
				return false;
			}

			$session_chosen_shipping_methods = (array) $session->get( 'chosen_shipping_methods' );

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce before its checkout hooks fire (WC_Checkout::process_checkout()); the value is cleaned via wc_clean()/wp_unslash() below, mirroring WC_Checkout::get_posted_data()'s own read of this exact key.
			$posted_shipping_method = isset( $_POST['shipping_method'] ) ? wc_clean( wp_unslash( $_POST['shipping_method'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated

			$chosen_shipping_methods = self::merge_chosen_shipping_methods( $session_chosen_shipping_methods, $posted_shipping_method );

			if ( empty( $chosen_shipping_methods ) ) {
				return false;
			}

			// The field-hiding list, not `pickup_method_ids()`: it also names WooCommerce's own pickup, whose choice
			// hides the same rows (and relaxes the same `required`) as ours. See Checkout_Config::field_policy_pickup_method_ids().
			return self::any_pickup_method_chosen( $chosen_shipping_methods, Checkout_Config::field_policy_pickup_method_ids() );
		}

		/**
		 * Instrument A's pure contribution. Every shipping country's locale entry gets
		 * the `field_order_preset` priorities and/or the region/postcode `remove`
		 * hide+unrequire, plus the settlement invariant (`city` shown and required,
		 * re-asserted LAST so nothing above it can clobber it).
		 *
		 * Creates a fresh per-country entry — and fresh per-field sub-arrays — for a
		 * country/field WC's own base locale has none for, rather than only merging into
		 * ones that already exist: {@see self::LATE}'s whole point is running AFTER
		 * WooCommerce's own `get_country_locale()` base map is already in `$locale`, and
		 * that method merges this filtered array back over its base map BY COUNTRY KEY —
		 * a new key for a real ISO country WC recognises (e.g. every one of the store's
		 * own shipping countries) is a completely normal per-country override, the exact
		 * same shape any third-party plugin's own `woocommerce_get_country_locale`
		 * callback already produces. Every field key is pre-seeded to `[]` when absent —
		 * not only the ones a setting actually touches — so a caller can always safely
		 * read e.g. `$out[$country]['country']` even when `field_order_preset` is off.
		 *
		 * Pure — touches no WordPress function, so unit tests call it directly.
		 *
		 * @since 2.0.2
		 *
		 * @param array<string, bool|string>                         $settings           `effective()` values, keyed by setting id
		 *                                                                                 (only `field_order_preset`/`region_field`/
		 *                                                                                 `postcode_field` are read).
		 * @param array<string, array<string, array<string, mixed>>> $locale             the locale array to contribute onto.
		 * @param string[]                                           $shipping_countries every shipping country of the store (S5).
		 * @param bool                                               $needs_shipping     whether the cart has anything to ship; when it has not,
		 *                                                                                the city's `hidden`/`required` are left as the locale had them (#1664).
		 *
		 * @return array<string, array<string, array<string, mixed>>>
		 */
		public static function locale_contribution( array $settings, array $locale, array $shipping_countries, bool $needs_shipping = true ): array {
			$preset           = ! empty( $settings['field_order_preset'] );
			$region_removed   = 'remove' === ( $settings['region_field'] ?? 'show' );
			$postcode_removed = 'remove' === ( $settings['postcode_field'] ?? 'show' );

			foreach ( $shipping_countries as $country ) {
				if ( ! isset( $locale[ $country ] ) ) {
					$locale[ $country ] = [];
				}

				foreach ( [ 'country', 'state', 'city', 'address_1', 'address_2', 'postcode' ] as $field ) {
					if ( ! isset( $locale[ $country ][ $field ] ) ) {
						$locale[ $country ][ $field ] = [];
					}
				}

				if ( $preset ) {
					/*
					 * The preset reorders the ADDRESS BLOCK only, and stays inside the band
					 * WooCommerce already reserves for it (measured on WC 11.0.1 via
					 * `WC_Countries::get_default_address_fields()`): first_name 10, last_name 20,
					 * company 30, country 40, address_1 50, address_2 60, city 70, state 80,
					 * postcode 90, phone 100, email 110.
					 *
					 * The design document proposed 10/20/30/40/50/60 for this block. Those numbers
					 * COLLIDE with the name block and were measured on the rig producing
					 * «Имя · Страна · Фамилия · Регион · Город …» — the customer's name split in
					 * half by address fields. Keeping the same relative order the design asks for
					 * (Страна > Регион > Город > Адрес > Кв. > Индекс) inside WC's own 40–90 band
					 * fixes that without touching any field the preset has no opinion about, and
					 * leaves a third-party field slotted at e.g. 45 sitting inside the address
					 * block rather than jumping ahead of the name.
					 */
					$locale[ $country ]['country']['priority']   = 40;
					$locale[ $country ]['state']['priority']     = 50;
					$locale[ $country ]['city']['priority']      = 60;
					$locale[ $country ]['address_1']['priority'] = 70;
					$locale[ $country ]['address_2']['priority'] = 80;
					$locale[ $country ]['postcode']['priority']  = 90;
				}

				if ( $region_removed ) {
					$locale[ $country ]['state']['hidden']   = true;
					$locale[ $country ]['state']['required'] = false;
				}

				if ( $postcode_removed ) {
					$locale[ $country ]['postcode']['hidden']   = true;
					$locale[ $country ]['postcode']['required'] = false;
				}

				// Settlement invariant (S8: present AND required) — re-asserted LAST. A city a field
				// editor hid is shown again: required but hidden is an order nobody can place (#2180).
				if ( $needs_shipping ) {
					$locale[ $country ]['city']['hidden']   = false;
					$locale[ $country ]['city']['required'] = true;
				}
			}

			return $locale;
		}

		/**
		 * Instrument B's pure contribution. A field the merchant set to `remove` is
		 * `unset()` from BOTH the `billing` and `shipping` sections, so it leaves the DOM
		 * entirely (T1/T2: removal is never done in JS, hiding is never done by
		 * unsetting). Classic checkout only, by construction — the block checkout never
		 * reads `woocommerce_checkout_fields`.
		 *
		 * `$pickup_chosen` (2.0.2, issue #362 pickup-required-relaxation fix, gotcha
		 * `js-hidden-checkout-field-is-still-required-server-side`): when TRUE and a field's
		 * effective value is `hide_for_pickup`, this method sets `required => false` for that
		 * field in BOTH sections — never `unset()`. The browser hides the row for the exact
		 * same condition (a pickup method chosen); `WC_Checkout::validate_posted_data()`
		 * checks presence, not visibility, so without this the customer is rejected on a row
		 * they cannot see. Relaxing (not removing) keeps the field posting so
		 * `pickup-mount.js`'s address-replacement can still fill it when
		 * `pickup_replace_address` is on, and leaves it harmlessly empty-and-optional when
		 * that option is off or the chosen point carries no matching value.
		 *
		 * Every write is `isset()`-guarded: a third-party field-manager plugin — or this
		 * SAME method's own `postcode_field=remove` branch, in the very call that is
		 * relaxing it — may already have removed the field. `hide_for_pickup` and `remove`
		 * are mutually exclusive VALUES of one setting, but the guard is not optional: it is
		 * what stops this method from resurrecting a field a plugin legitimately removed.
		 *
		 * Pure — touches no WordPress function, so unit tests call it directly.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Added `$pickup_chosen` and `address_field`/`postcode_field`
		 *              `hide_for_pickup` required-relaxation (issue #362 pickup-required-
		 *              relaxation fix).
		 *
		 * @param array<string, bool|string>                         $settings       `effective()` values, keyed by setting id
		 *                                                                            (`region_field`/`address_field`/`postcode_field` are read).
		 * @param array<string, array<string, array<string, mixed>>> $fields         the checkout fields array to contribute onto.
		 * @param bool                                               $pickup_chosen whether a pickup shipping method is currently chosen
		 *                                                                           — see {@see self::pickup_method_chosen()}.
		 *
		 * @return array<string, array<string, array<string, mixed>>>
		 */
		public static function checkout_fields_contribution( array $settings, array $fields, bool $pickup_chosen ): array {
			$region_removed   = 'remove' === ( $settings['region_field'] ?? 'show' );
			$postcode_removed = 'remove' === ( $settings['postcode_field'] ?? 'show' );

			$address_hidden_for_pickup  = self::hidden_for_pickup( $settings, 'address_field', $pickup_chosen );
			$postcode_hidden_for_pickup = self::hidden_for_pickup( $settings, 'postcode_field', $pickup_chosen );

			foreach ( [ 'billing', 'shipping' ] as $section ) {
				if ( ! isset( $fields[ $section ] ) || ! is_array( $fields[ $section ] ) ) {
					continue;
				}

				if ( $region_removed ) {
					unset( $fields[ $section ][ $section . '_state' ] );
				}

				if ( $postcode_removed ) {
					unset( $fields[ $section ][ $section . '_postcode' ] );
				}

				if ( $address_hidden_for_pickup && isset( $fields[ $section ][ $section . '_address_1' ] ) ) {
					$fields[ $section ][ $section . '_address_1' ]['required'] = false;
				}

				if ( $postcode_hidden_for_pickup && isset( $fields[ $section ][ $section . '_postcode' ] ) ) {
					$fields[ $section ][ $section . '_postcode' ]['required'] = false;
				}
			}

			return $fields;
		}

		/**
		 * Whether a setting's `hide_for_pickup` value is in force right now: the merchant chose it AND a
		 * pickup method is chosen. The one place that reads the condition — the checkout instrument
		 * ({@see self::checkout_fields_contribution()}) and the admin order wizard
		 * ({@see self::address_rules_for()}) both ask it, so the two can never disagree on when a row
		 * is hidden.
		 *
		 * Pure — touches no WordPress function.
		 *
		 * @since 2.0.2
		 *
		 * @param array<string, bool|string> $settings      `effective()` values, keyed by setting id.
		 * @param string                     $setting_id    `address_field` or `postcode_field`.
		 * @param bool                       $pickup_chosen whether a pickup shipping method is chosen.
		 *
		 * @return bool
		 */
		private static function hidden_for_pickup( array $settings, string $setting_id, bool $pickup_chosen ): bool {
			return $pickup_chosen && 'hide_for_pickup' === ( $settings[ $setting_id ] ?? 'show' );
		}

		/**
		 * The delivery-address field rules for one country, as the checkout applies them — what the admin
		 * order wizard's «Адрес» step shows and what the save-time check enforces (#985).
		 *
		 * The SAME policy object, no second copy of the rule: the store-level settings come from
		 * {@see self::effective()}, the base is WooCommerce's own field set for the country
		 * ({@see \WC_Countries::get_address_fields()}), and the two instruments' pure contributions do the
		 * rest ({@see self::address_rules_for()}). Third-party field managers are NOT replayed — they hook
		 * `woocommerce_checkout_fields`, which needs a customer session this admin request does not have.
		 *
		 * Returns `[]` when there is nothing to say — WooCommerce is absent, or no country is given — which
		 * callers must read as «no rule», never as «every field removed».
		 *
		 * @since 2.0.2
		 *
		 * @param string $country       ISO country code of the delivery address.
		 * @param bool   $pickup_chosen whether the chosen tariff is a pickup one.
		 *
		 * @return array<string, array{required: bool, hidden: bool, removed: bool}>
		 */
		public function address_rules( string $country, bool $pickup_chosen ): array {
			$country = strtoupper( trim( $country ) );

			if ( '' === $country || ! function_exists( 'WC' ) || ! WC()->countries ) {
				return [];
			}

			return self::address_rules_for(
				$this->effective(),
				(array) WC()->countries->get_address_fields( $country, 'shipping_' ),
				$country,
				$pickup_chosen
			);
		}

		/**
		 * Pure core of {@see self::address_rules()}: folds the policy's own contributions into WooCommerce's
		 * address fields for one country and reads the verdict per field.
		 *
		 * Per field (`country`, `state`, `city`, `address_1`, `address_2`, `postcode`):
		 *  - `removed`  — the checkout does not have the field at all (the merchant's «Удалять»): its value
		 *                 never reaches an order.
		 *  - `hidden`   — the row is not shown: removed, hidden by the country's locale, or hidden while a
		 *                 pickup method is chosen (`hide_for_pickup`; the value may still be stored).
		 *  - `required` — the customer must fill it. Never true for a hidden field: a rule that demands what
		 *                 nobody can act on is the defect gotcha
		 *                 `the-checkout-required-rule-has-two-halves-and-fixing-one-leaves-the-other` records.
		 *
		 * The locale contribution is applied for THIS country explicitly rather than trusted to the
		 * `woocommerce_get_country_locale` filter: that filter reaches only the store's shipping countries,
		 * and a manager may place an order for any country.
		 *
		 * Pure — touches no WordPress function, so unit tests call it directly.
		 *
		 * @since 2.0.2
		 *
		 * @param array<string, bool|string>         $settings       `effective()` values, keyed by setting id.
		 * @param array<string, array<string,mixed>> $address_fields WooCommerce's `shipping_`-prefixed address fields for the country.
		 * @param string                             $country        ISO country code.
		 * @param bool                               $pickup_chosen  whether the chosen tariff is a pickup one.
		 *
		 * @return array<string, array{required: bool, hidden: bool, removed: bool}>
		 */
		public static function address_rules_for( array $settings, array $address_fields, string $country, bool $pickup_chosen ): array {
			$keys         = [ 'country', 'state', 'city', 'address_1', 'address_2', 'postcode' ];
			$contribution = self::locale_contribution( $settings, [], [ $country ] )[ $country ] ?? [];

			foreach ( $contribution as $key => $props ) {
				if ( isset( $address_fields[ 'shipping_' . $key ] ) && is_array( $address_fields[ 'shipping_' . $key ] ) ) {
					$address_fields[ 'shipping_' . $key ] = array_merge( $address_fields[ 'shipping_' . $key ], array_intersect_key( $props, array_flip( [ 'hidden', 'required' ] ) ) );
				}
			}

			$fields = self::checkout_fields_contribution( $settings, [ 'shipping' => $address_fields ], $pickup_chosen )['shipping'];
			$rules  = [];

			foreach ( $keys as $key ) {
				$field   = $fields[ 'shipping_' . $key ] ?? null;
				$removed = ! is_array( $field );
				$hidden  = $removed
					|| ! empty( $field['hidden'] )
					|| ( 'address_1' === $key && self::hidden_for_pickup( $settings, 'address_field', $pickup_chosen ) )
					|| ( 'postcode' === $key && self::hidden_for_pickup( $settings, 'postcode_field', $pickup_chosen ) );

				$rules[ $key ] = [
					'required' => ! $hidden && ! empty( $field['required'] ),
					'hidden'   => $hidden,
					'removed'  => $removed,
				];
			}

			return $rules;
		}

		/**
		 * Whether ANY entry in a `chosen_shipping_methods`-shaped array names one of the
		 * given pickup method ids (2.0.2, issue #362 pickup-required-relaxation fix).
		 *
		 * `chosen_shipping_methods` carries one entry PER SHIPPING PACKAGE — WooCommerce
		 * supports split shipments (multiple packages), each with its own chosen method.
		 * "ANY package is pickup" is deliberately the rule, not "every package" or "only
		 * the first": relaxing `required` can never make an order MORE likely to be
		 * rejected than the browser already allowed — the JS hides the row store-wide off
		 * a single boolean, not per package — so treating one pickup package among several
		 * as pickup-chosen is the safe direction. Being stricter than the UI here is
		 * exactly how the bug this method fixes was created in the first place.
		 *
		 * Matching reuses {@see \Woodev\Framework\Shipping\Checkout\Checkout_Handler::chosen_method_matches()}
		 * verbatim — the same `$chosen === $id || 0 === strpos( $chosen, $id . ':' )` rule
		 * `Checkout_Handler::validate()` already applies to pickup-slot requiredness — so a
		 * chosen value posted as `method_id:instance_id` matches the bare id exactly like it
		 * does everywhere else in this codebase.
		 *
		 * Pure — touches no WordPress function, so unit tests call it directly with plain
		 * arrays; no `WC()->session` mocking required.
		 *
		 * @since 2.0.2
		 *
		 * @param array<int|string, mixed> $chosen_shipping_methods `WC()->session`'s `chosen_shipping_methods`
		 *                                                            value, one raw method value per package.
		 * @param string[]                 $pickup_method_ids        Pickup method ids — see
		 *                                                            {@see \Woodev\Framework\Shipping\Checkout\Checkout_Config::pickup_method_ids()}.
		 *
		 * @return bool
		 */
		public static function any_pickup_method_chosen( array $chosen_shipping_methods, array $pickup_method_ids ): bool {
			if ( empty( $pickup_method_ids ) ) {
				return false;
			}

			foreach ( $chosen_shipping_methods as $chosen ) {
				if ( is_string( $chosen ) && Checkout_Handler::chosen_method_matches( $chosen, $pickup_method_ids ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Pure merge of WooCommerce's own two representations of "the chosen shipping
		 * methods" — POSTED wins over SESSION, per package index (Codex P0 follow-up,
		 * issue #362 pickup-required-relaxation fix).
		 *
		 * Why the session alone is not enough — verified in the vendored
		 * `woocommerce.latest-stable/includes/class-wc-checkout.php` (WC 10.x):
		 * `WC_Checkout::process_checkout()` calls, IN THIS ORDER —
		 *
		 *  1. `$posted_data = $this->get_posted_data();` (process_checkout() line 1381).
		 *     `get_posted_data()` (line 790) walks `$this->get_checkout_fields()`
		 *     (line 332), which — on its FIRST call this request — runs
		 *     `initialize_checkout_fields()` (line 242) and applies
		 *     `woocommerce_checkout_fields` right there (line 310), THEN caches the
		 *     result in `$this->fields`. This is where OUR late filter (and therefore
		 *     {@see self::pickup_method_chosen()}) actually runs.
		 *  2. `$this->update_session( $posted_data );` (line 1385) — only AFTER step 1 —
		 *     is what writes this submit's posted `shipping_method[]` into
		 *     `WC()->session`'s `chosen_shipping_methods`.
		 *  3. `$this->validate_checkout( $posted_data, $errors );` (line 1396) reuses the
		 *     fields `$this->fields` ALREADY cached in step 1 — `validate_posted_data()`
		 *     never re-applies the filter.
		 *
		 * So at the moment this policy decides, `WC()->session` can still hold whatever
		 * the LAST `update_order_review` AJAX call (or a previous request) left there —
		 * one submit stale relative to what the customer just clicked "Place order" with.
		 * Both stale directions are real and asymmetric in cost: session-courier +
		 * posted-pickup would reject a valid order on invisible fields (the ORIGINAL bug,
		 * back); session-pickup + posted-courier would silently accept an order with
		 * genuinely empty, VISIBLE address fields (worse — no error at all). The next
		 * person WILL be tempted to "simplify" this back to a plain session read; this
		 * docblock is the reason not to.
		 *
		 * The merge itself follows `WC_Checkout::update_session()`: start from the
		 * session's array, overwrite ONLY the package indices present in the posted
		 * value, and skip any entry that isn't a string — or is empty, which current
		 * WooCommerce ignores too, as it names no listed rate (#1825). So a value
		 * posted as `method_id:instance_id` still reaches
		 * {@see self::any_pickup_method_chosen()} in the form it already knows how to
		 * match.
		 *
		 * Pure — touches no WordPress function, so unit tests call it directly with
		 * plain arrays; no `WC()->session`/`$_POST` mocking required.
		 *
		 * @since 2.0.2
		 *
		 * @param array<int|string, mixed> $session_chosen_shipping_methods `WC()->session`'s `chosen_shipping_methods` value.
		 * @param mixed                    $posted_shipping_method          the raw posted `shipping_method` value — an
		 *                                                                   array when submitted, or WooCommerce's own `''`
		 *                                                                   default when the key is absent (a plain render).
		 *
		 * @return array<int|string, mixed>
		 */
		public static function merge_chosen_shipping_methods( array $session_chosen_shipping_methods, $posted_shipping_method ): array {
			if ( ! is_array( $posted_shipping_method ) ) {
				return $session_chosen_shipping_methods;
			}

			foreach ( $posted_shipping_method as $i => $value ) {
				if ( ! is_string( $value ) || '' === $value ) {
					continue;
				}

				$session_chosen_shipping_methods[ $i ] = $value;
			}

			return $session_chosen_shipping_methods;
		}

		/**
		 * Makes a checkout field required, and drops the «optional» mark a field editor left on it
		 * (issue #2182).
		 *
		 * Setting `required` alone is not enough: Checkout Field Editor tags a field the merchant
		 * made optional with a row class, and its checkout script turns every row carrying that class
		 * back into «(optional)» after each country change, while the server still demands a value.
		 *
		 * Pure — touches no WordPress function.
		 *
		 * @since 2.1.40
		 *
		 * @param array<string, mixed> $field checkout field args.
		 *
		 * @return array<string, mixed>
		 */
		public static function require_field( array $field ): array {
			$field['required'] = true;

			if ( isset( $field['class'] ) && is_array( $field['class'] ) ) {
				$field['class'] = array_values( array_diff( $field['class'], self::OPTIONAL_MARK_CLASSES ) );
			}

			return $field;
		}

		/**
		 * Restores the settlement-field invariants a third-party field-manager plugin
		 * broke (S8, design §4.4): `*_city` must EXIST in both the `billing` and
		 * `shipping` sections of the final checkout fields array, and must be
		 * `required`. Runs after {@see self::checkout_fields_contribution()} — and,
		 * by virtue of {@see self::LATE}, after WooCommerce's own defaults and any
		 * third-party field manager — so it restores exactly what got removed or
		 * relaxed. Everything else about `city` (label, class, priority, …) and every
		 * OTHER field is left untouched — that is the field manager's business, not
		 * this framework's (S8's own words: the framework overrides only the values
		 * that are not WC defaults, nothing more). The one class exception: restoring
		 * `required` also drops a field editor's «optional» marker class
		 * ({@see self::require_field()}, #2182).
		 *
		 * Every restoration is recorded into {@see self::$overrides} (never applied
		 * silently) so {@see self::persist_overrides()} can turn it into a report the
		 * admin «Доставка» tab surfaces via
		 * {@see \Woodev\Framework\Shipping\Checkout\Checkout_Field_Settings::get_section_note()}.
		 * {@see self::$overrides} is reset at the START of every call — this method
		 * describes the outcome of THIS pass over `$fields` only.
		 *
		 * Deliberately an INSTANCE method, not one of this class's other `_contribution()`
		 * statics: unlike those, it has an observable side effect ({@see self::$overrides})
		 * that is itself part of the contract (design §4.4 names
		 * `Checkout_Field_Policy::get_overrides()` as the read side of it) — Task 7's
		 * unit tests construct a plain `new self()` and call this method directly,
		 * exactly like the existing pure statics are called directly, without needing
		 * a WordPress runtime.
		 *
		 * @since 2.0.2
		 * @since 2.1.40 Restoring `required` drops a field editor's «optional» marker class
		 *               (issue #2182).
		 *
		 * @param array<string, array<string, array<string, mixed>>> $fields                 the checkout fields array to restore invariants onto — normally
		 *                                                                                     the result of {@see self::checkout_fields_contribution()}.
		 * @param array<string, array<string, mixed>>                $default_address_fields WC's default address-field template
		 *                                                                                    ({@see \WC_Countries::get_default_address_fields()}), UNPREFIXED
		 *                                                                                    keys (`city`, not `billing_city`) — the source for re-inserting
		 *                                                                                    a `city` field a plugin removed entirely.
		 *
		 * @return array<string, array<string, array<string, mixed>>>
		 */
		public function restore_invariants( array $fields, array $default_address_fields ): array {
			$this->overrides = [];

			$default_city = $default_address_fields['city'] ?? [];

			foreach ( [ 'billing', 'shipping' ] as $section ) {
				if ( ! isset( $fields[ $section ] ) || ! is_array( $fields[ $section ] ) ) {
					continue;
				}

				$key = $section . '_city';

				if ( ! isset( $fields[ $section ][ $key ] ) || ! is_array( $fields[ $section ][ $key ] ) ) {
					/*
					 * BOTH halves of the invariant are asserted here, not just presence.
					 * `$default_address_fields` comes from `WC_Countries::get_default_address_fields()`,
					 * which is itself filterable through `woocommerce_default_address_fields` — the very
					 * hook a third-party field manager would use to relax `city`. Re-inserting that
					 * template verbatim could therefore restore an OPTIONAL settlement field while
					 * reporting a successful restoration. The same hole opens when the template is
					 * unavailable at all (no WooCommerce runtime), where `$default_city` is `[]`.
					 */
					$fields[ $section ][ $key ] = self::require_field( $default_city );

					$this->overrides[] = [
						'field' => 'city',
						'section' => $section,
						'what' => 'restored',
					];

					continue;
				}

				if ( empty( $fields[ $section ][ $key ]['required'] ) ) {
					$fields[ $section ][ $key ] = self::require_field( $fields[ $section ][ $key ] );

					$this->overrides[] = [
						'field' => 'city',
						'section' => $section,
						'what' => 'required',
					];
				}
			}

			return $fields;
		}

		/**
		 * The overrides {@see self::restore_invariants()} recorded on its most recent
		 * call — part of this class's public contract (design §4.4).
		 *
		 * @since 2.0.2
		 *
		 * @return array<int, array{field: string, section: string, what: string}>
		 */
		public function get_overrides(): array {
			return $this->overrides;
		}

		/**
		 * WC's default address-field template ({@see \WC_Countries::get_default_address_fields()}),
		 * the source {@see self::restore_invariants()} re-inserts a removed `city`
		 * field from. Guarded for the unit suite (no `WC()` there), same shape as
		 * {@see self::shipping_countries()}: returns `[]`, which degrades
		 * `restore_invariants()`'s re-insertion to an empty stub rather than failing —
		 * harmless outside a real WooCommerce runtime.
		 *
		 * Card #147 audit: not reachable as a live REST/GET degradation — see
		 * {@see \Woodev\Framework\Shipping\Checkout\Checkout_Handler::wc_country_codes()}'s
		 * own docblock for the proof that `WC()->countries` is set unconditionally in
		 * `WooCommerce::init()`, independent of request type. This guard only fires
		 * when WooCommerce itself is inactive.
		 *
		 * @since 2.0.2
		 *
		 * @return array<string, array<string, mixed>>
		 */
		private function default_address_fields(): array {
			if ( ! function_exists( 'WC' ) || ! WC()->countries ) {
				return [];
			}

			return WC()->countries->get_default_address_fields();
		}

		/**
		 * Persists {@see self::$overrides} to {@see self::OPTION_LAST_OVERRIDES} for
		 * {@see \Woodev\Framework\Shipping\Checkout\Checkout_Field_Settings::get_section_note()}
		 * to read from a later (wp-admin) request — a write on a frontend checkout
		 * READ path, so guarded hard: only writes when the report is non-empty AND
		 * differs from what is already stored.
		 *
		 * The control case (S8): once a checkout render finds NOTHING to restore, any
		 * previously stored report is actively deleted — the note disappears on the
		 * very next observation once the offending plugin stops interfering, rather
		 * than lingering and accusing a plugin that may no longer even be active.
		 *
		 * @since 2.0.2
		 *
		 * @return void
		 */
		private function persist_overrides(): void {
			$stored = (array) get_option( self::OPTION_LAST_OVERRIDES, [] );

			if ( empty( $this->overrides ) ) {
				if ( ! empty( $stored ) ) {
					delete_option( self::OPTION_LAST_OVERRIDES );
				}

				return;
			}

			if ( $this->overrides !== $stored ) {
				update_option( self::OPTION_LAST_OVERRIDES, $this->overrides, false );
			}
		}
	}

endif;
