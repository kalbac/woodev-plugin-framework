<?php
/**
 * Woodev Checkout Handler
 *
 * The checkout orchestration backbone (spec §4.2): injects the plugin's
 * {@see Checkout_Fields} into the WooCommerce checkout, reads + sanitizes +
 * validates posted data, and saves the surviving values onto the order in an
 * HPOS-safe way via {@see \Woodev_Order_Compatibility}. Each step fires a forward
 * framework hook so the host plugin can attach its own `handle_*` callbacks.
 *
 * Contract-neutral by construction: field ids are supplied by the host plugin
 * (via `Checkout_Fields`), and the per-field order-meta key IS that plugin-supplied
 * id — the framework hardcodes no installed-site contract string here. The hooks
 * introduced by this class are NEW forward contracts, not renames of any existing
 * installed-site hook.
 *
 * See docs-internal/platform-v2-s1-shipping-spec.md §4.2.
 *
 * @since 1.5.0
 */

namespace Woodev\Framework\Shipping\Checkout;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
} // Exit if accessed directly

if ( ! class_exists( '\\Woodev\\Framework\\Shipping\\Checkout\\Checkout_Handler' ) ) :

	/**
	 * Orchestrates custom checkout fields through the WooCommerce checkout.
	 *
	 * Holds a {@see Checkout_Fields} definition set and runs posted data through the
	 * uniform `sanitize → validate → save` pipeline. Sanitization and validation are
	 * delegated per field to the descriptor's callback seams; persistence is delegated
	 * to {@see \Woodev_Order_Compatibility} so it stays HPOS-safe. Every stage fires a
	 * forward hook, namespaced by a plugin-supplied token, so plugins can react without
	 * the framework owning any contract value.
	 *
	 * @since 1.5.0
	 */
	class Checkout_Handler {

		/**
		 * Name of the hidden input the My Account address form carries the picked settlement
		 * record in (issue #332) — written by `location-cascade.js` (`ACCOUNT_RECORD_FIELD`),
		 * read on «Save address» by {@see self::posted_picked_record()}.
		 *
		 * @since 2.0.2
		 */
		public const ACCOUNT_RECORD_FIELD = 'woodev_location_record';

		/**
		 * Order meta holding the checkout's selected settlement record for the admin editor.
		 */
		public const ORDER_LOCATION_META_KEY = '_woodev_shipping_checkout_location';

		/**
		 * Id of the hidden node carrying the live `wp_rest` nonce for the location routes (#1426).
		 *
		 * One node for the whole fleet, never one per carrier plugin: every plugin's handler registers the
		 * same static print/fragment callbacks, which WordPress collapses into one.
		 */
		public const LOCATION_NONCE_NODE_ID = 'woodev-location-nonce';

		/**
		 * @var Checkout_Fields the field definitions this handler manages
		 */
		private Checkout_Fields $fields;

		/**
		 * @var string plugin-supplied token that namespaces this handler's forward hooks
		 */
		private string $hook_prefix;

		/**
		 * The Location Provider layer's service façade (location-provider layer
		 * Task 9). `null` until it is injected, adopted from the owning plugin
		 * ({@see self::adopt_location_service()}, #1036) or lazily built by
		 * {@see self::location_service()} — mirrors
		 * {@see \Woodev\Framework\Shipping\Rest_Api\Location_Controller}'s own
		 * "optional constructor collaborator, defaults to a fresh instance" test
		 * seam. The layer's actual state lives in `WC()->session`/user meta/store
		 * options, not in this object, so which instance answers `is_active()` never
		 * matters — but the memoized default-locality lookup IS per instance, which is
		 * why {@see \Woodev\Framework\Shipping\Shipping_Plugin} hands every
		 * handler it registers the plugin's one shared instance.
		 *
		 * @since 2.0.2
		 * @var \Woodev\Framework\Shipping\Location\Location_Service|null
		 */
		private ?\Woodev\Framework\Shipping\Location\Location_Service $location_service;

		/**
		 * Shipping method ids that unconditionally require a non-empty pickup field.
		 *
		 * Populated via {@see set_requires_pickup_methods()}. `null` (never called) means
		 * "derive it": {@see validate()} falls back to
		 * {@see Checkout_Config::pickup_method_ids()}, resolved LAZILY at validate() time —
		 * never here at construction, which can run before WooCommerce has lazily loaded
		 * the shipping-method class at all (issue #709). Explicitly calling
		 * {@see set_requires_pickup_methods()} — even with `[]` — is a real override that
		 * disables the backstop entirely, distinct from never having called it.
		 *
		 * When resolved non-empty, {@see validate()} runs an independent backstop guard
		 * after the per-field loop to ensure a pickup method can never be placed without a
		 * pickup point — regardless of the field's condition-spec.
		 *
		 * @since 1.5.0
		 * @since 2.0.2 `null` (never set) now means "derive from `pickup_method_ids()`"
		 *              rather than "never enforce" (issue #709).
		 *
		 * @var string[]|null
		 */
		private ?array $requires_pickup_methods = null;

		/**
		 * Whether {@see reconcile_pickup_declarations()} has already run this request,
		 * PER HANDLER IDENTITY (issue #709; keying fixed for #736). Process-static, not
		 * per-instance, so several `Checkout_Handler` objects built for the SAME plugin
		 * within one request still only reconcile once — but keyed by {@see self::plugin_id()}
		 * so that several DIFFERENT plugins, each building their own handler, are each
		 * reconciled independently. A bare per-request bool (the original #709 shape) let
		 * only the first handler constructed ever run this check — every other plugin's
		 * declarations went unchecked for the rest of the request.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Keyed by {@see self::plugin_id()} instead of a single bool (#736).
		 *
		 * @var array<string, bool>
		 */
		private static array $pickup_declarations_reconciled = [];

		/**
		 * @var bool Whether Store API extension data has been registered this request.
		 */
		private static bool $hidden_reason_endpoint_registered = false;

		/**
		 * Store API namespace for admin-only hidden method explanations.
		 */
		private const HIDDEN_REASON_EXTENSION = 'woodev-shipping-hidden-reasons';

		/**
		 * Registry of native WC field ids claimed by each plugin_id.
		 *
		 * Used by {@see guard_native_field_conflicts()} to detect multi-plugin
		 * conflicts at registration time. Keyed by field id, then by plugin_id; the value
		 * is that plugin's claim signature for the id (see {@see self::native_claim_signature()}).
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Holds every plugin's claim, not only the last: a third plugin
		 *              must be checked against ALL earlier claims.
		 *
		 * @var array<string, array<string, string>>
		 */
		private static array $native_field_registry = [];

		/**
		 * Every `Checkout_Handler` that has called {@see self::register()} this request.
		 *
		 * Exists ONLY so {@see self::apply_gateway_coordination()} — a `public static`
		 * callback, deliberately deduplicated by WordPress's own hook storage (see that
		 * method's docblock) so it fires exactly once no matter how many carrier plugins
		 * register a handler — can still reach each plugin's OWN pickup-slot field ids to
		 * resolve the chosen pickup point. Those field ids are plugin-supplied and opaque to
		 * the framework ({@see self::pickup_slot_fields()} is deliberately per-instance), so
		 * a static callback with no `$this` has no other way to reach them.
		 *
		 * List-indexed, not keyed — nothing here is ever looked up by identity, only iterated.
		 *
		 * @since 2.0.2
		 *
		 * @var self[]
		 */
		private static array $instances = [];

		/**
		 * Constructor.
		 *
		 * @since 1.5.0
		 * @since 2.0.2 Added the optional `$location_service` collaborator
		 *              (location-provider layer Task 9).
		 *
		 * @param Checkout_Fields                                           $fields           field definitions to inject and handle
		 * @param string                                                    $hook_prefix      plugin-supplied token (e.g. the plugin id) that
		 *     namespaces this handler's forward hooks so each plugin's hooks stay distinct;
		 *     defaults to none, yielding bare `woodev_shipping_*` hooks
		 * @param \Woodev\Framework\Shipping\Location\Location_Service|null $location_service Location Provider layer façade; `null`
		 *        (the default) uses the plugin's shared instance once
		 *        {@see \Woodev\Framework\Shipping\Shipping_Plugin} registers the handler, or
		 *        lazily builds a fresh one on first use when it never does — see
		 *        {@see self::adopt_location_service()} and {@see self::location_service()}.
		 *        An injected instance is never replaced.
		 */
		public function __construct(
			Checkout_Fields $fields,
			string $hook_prefix = '',
			?\Woodev\Framework\Shipping\Location\Location_Service $location_service = null
		) {
			$this->fields           = $fields;
			$this->hook_prefix      = $hook_prefix;
			$this->location_service = $location_service;
		}

		/**
		 * Gets the Location Provider layer's service façade, building a default
		 * instance on first use (location-provider layer Task 9). See the
		 * {@see self::$location_service} property docblock for why a lazily-built
		 * default is equivalent to any plugin-supplied instance.
		 *
		 * @since 2.0.2
		 *
		 * @return \Woodev\Framework\Shipping\Location\Location_Service
		 */
		private function location_service(): \Woodev\Framework\Shipping\Location\Location_Service {
			return $this->location_service ??= new \Woodev\Framework\Shipping\Location\Location_Service();
		}

		/**
		 * Adopts the owning plugin's Location Provider façade (#1036), unless one was injected
		 * explicitly through the constructor or this handler has already built a default.
		 *
		 * Called by {@see \Woodev\Framework\Shipping\Shipping_Plugin} right before it registers
		 * the handler — the framework's wiring, not plugin code. The memoized default locality
		 * lives on the {@see Location_Service} INSTANCE, so a handler holding its own instance
		 * would make a failing provider cost one more wait per render on top of the pickup
		 * handler's and the selection scope's.
		 *
		 * @internal
		 *
		 * @since 2.0.2
		 *
		 * @param \Woodev\Framework\Shipping\Location\Location_Service $service The plugin's shared façade.
		 *
		 * @return void
		 */
		public function adopt_location_service( \Woodev\Framework\Shipping\Location\Location_Service $service ): void {
			if ( null === $this->location_service ) {
				$this->location_service = $service;
			}
		}

		/**
		 * The location block the Checkout Blocks locality chooser reads (SP-11 C-1, #1087), or `null`
		 * when the location layer is inactive — the chooser then stays hidden.
		 *
		 * It is the SAME `location` block the classic checkout localizes ({@see Checkout_Config::build_location_block()}):
		 * one provider chain, one set of country/level/owner answers, one customer chain. Fleet-wide, not
		 * per plugin — see {@see Blocks\Locality_Blocks} for why the first registered handler may answer
		 * for all of them.
		 *
		 * Plus one Blocks-only key, `selection` — see {@see Checkout_Config::build_location_config()}.
		 *
		 * @internal
		 *
		 * @since 2.0.2
		 *
		 * @return array<string, mixed>|null
		 */
		public function locality_blocks_config(): ?array {
			return ( new Checkout_Config(
				$this->plugin_id(),
				rtrim( rest_url( 'woodev/v1' ), '/' ),
				wp_create_nonce( 'wp_rest' ),
				$this->wc_country_codes(),
				$this->location_service(),
				null
			) )->build_location_config();
		}

		/**
		 * Prints the hidden node that carries the location routes' live `wp_rest` nonce (#1426).
		 *
		 * The nonce baked into the page-load config goes stale on a page cache: the page is served for up to
		 * the cache lifetime, a `wp_rest` nonce lives 12–24 hours, and one minted for a logged-in visitor
		 * never validates for a guest. `location-cascade.js` therefore reads the node instead, which
		 * {@see self::inject_location_nonce_fragment()} replaces on every `update_checkout` — a request a
		 * page cache never serves. It must exist in the first render: WooCommerce replaces only the
		 * fragments whose selector it finds. Mirrors `Pickup_Handler::print_nonce_node()`.
		 *
		 * @internal
		 *
		 * @since 2.0.10
		 *
		 * @return void
		 */
		public static function print_location_nonce_node(): void {
			if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
				return;
			}

			// Not `live`: this first render may come from a page cache, so it must not tell the cascade
			// who is looking — only a refreshed node does (see location_nonce_node_markup()).
			$markup = self::location_nonce_node_markup( false );

			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped at build time.
			echo $markup;
		}

		/**
		 * Replaces the location nonce node on every checkout refresh (#1426).
		 *
		 * Adds exactly one key to the shared fragment array and returns it, never replaces it.
		 *
		 * @internal
		 *
		 * @since 2.0.10
		 *
		 * @param array<string, string> $fragments the checkout fragments collected so far.
		 *
		 * @return array<string, string>
		 */
		public static function inject_location_nonce_fragment( array $fragments ): array {
			$fragments[ '#' . self::LOCATION_NONCE_NODE_ID ] = self::location_nonce_node_markup( true );

			return $fragments;
		}

		/**
		 * The node's markup — one builder for the first render and its replacement, so the two cannot diverge.
		 *
		 * A `$live` node (the `update_checkout` fragment) also says whether the visitor is logged in:
		 * `location-cascade.js` signs a logged-in customer's reads with the nonce and lets only a guest
		 * read without one. It is carried by the fragment alone because that is an AJAX answer computed
		 * for THIS request's cookies and never served from a page cache; the first render, which a cache
		 * may have captured for somebody else, carries no such claim.
		 *
		 * @since 2.0.10
		 *
		 * @param bool $live whether the markup is a live (uncached) answer.
		 *
		 * @return string
		 */
		private static function location_nonce_node_markup( bool $live ): string {
			return sprintf(
				'<span id="%1$s" data-woodev-location-nonce="%2$s"%3$s hidden></span>',
				esc_attr( self::LOCATION_NONCE_NODE_ID ),
				esc_attr( wp_create_nonce( 'wp_rest' ) ),
				$live
					? sprintf( ' data-woodev-location-live="1" data-woodev-location-auth="%s"', is_user_logged_in() ? '1' : '0' )
					: ''
			);
		}

		/**
		 * Adds the customer's chosen locality to every shipping package, so WooCommerce's rate cache
		 * is keyed by it (SP-11 C-1, #1087).
		 *
		 * WooCommerce reuses a package's stored rates while the package hashes the same
		 * (`WC_Shipping::calculate_shipping_for_package()`: `shipping_for_package_N` /
		 * `package_hash`), and the hash covers the destination, not the framework's saved record. A
		 * carrier that rates by the record therefore kept the OLD rates when only the record changed
		 * — a locality picked for a city the address already named, a selection cleared with the
		 * address left alone, a `/forget` landing after the address was already rated.
		 *
		 * The package hash is used rather than clearing `shipping_for_package_N` on save/forget
		 * because it is STATELESS: whichever request rates next computes the hash from the chain as
		 * it stands then, in any order of arrival. A cleared session key is itself session state — a
		 * concurrent request that loaded the session earlier writes the old rates straight back
		 * (the session is one last-writer-wins blob).
		 *
		 * Static, so N shipping plugins register ONE callback (see {@see self::apply_gateway_coordination()}).
		 * An implicit record adds nothing — {@see \Woodev\Framework\Shipping\Location\Location_Service::get_customer_provenance()}.
		 *
		 * @internal
		 *
		 * @since 2.0.2
		 *
		 * @param mixed $packages The cart's shipping packages.
		 *
		 * @return mixed
		 */
		public static function add_location_provenance_to_packages( $packages ) {
			if ( ! is_array( $packages ) || [] === $packages || [] === self::$instances ) {
				return $packages;
			}

			$service = self::$instances[0]->location_service();

			if ( ! $service->is_active() ) {
				return $packages;
			}

			$provenance = $service->get_customer_provenance();

			if ( '' === $provenance ) {
				return $packages;
			}

			foreach ( $packages as $key => $package ) {
				if ( is_array( $package ) ) {
					$packages[ $key ]['woodev_location'] = $provenance;
				}
			}

			return $packages;
		}

		/**
		 * Gets the field definitions this handler manages.
		 *
		 * @since 1.5.0
		 *
		 * @return Checkout_Fields
		 */
		public function get_fields(): Checkout_Fields {
			return $this->fields;
		}

		/**
		 * Registers the shipping method ids that unconditionally require a pickup point.
		 *
		 * When set, {@see validate()} runs an independent backstop guard (separate from the
		 * per-field condition-spec loop) that blocks checkout whenever one of these methods
		 * is active and the first `is_pickup_slot` field is blank. This catches the case
		 * where a malformed or missing condition-spec would otherwise silently let an order
		 * place without a mandatory pickup point.
		 *
		 * CALLING THIS IS NOW OPTIONAL (issue #709). A plugin that never calls it gets the
		 * SAME backstop for free, derived from
		 * {@see Checkout_Config::pickup_method_ids()} — i.e. from every registered method's
		 * own {@see \Woodev\Framework\Shipping\Shipping_Method::is_pickup_shipping()} — rather
		 * than no backstop at all. Calling this explicitly, even with `[]`, is a real
		 * override: `[]` disables the backstop, distinct from never calling it (see
		 * {@see self::$requires_pickup_methods}'s own docblock).
		 *
		 * @since 2.0.2
		 * @since 2.0.2 No longer required for the backstop to run at all — an uncalled
		 *              instance now derives its list instead of leaving the backstop off
		 *              (issue #709).
		 *
		 * @param string[] $ids Shipping method ids, e.g. `[ 'carrier_pickup', 'carrier_pickup_express' ]`.
		 *
		 * @return void
		 */
		public function set_requires_pickup_methods( array $ids ): void {
			$this->requires_pickup_methods = array_values( $ids );
		}

		/**
		 * Wires the handler into the WooCommerce checkout.
		 *
		 * Hooks field injection onto `woocommerce_checkout_fields`, posted-data
		 * validation onto the `woocommerce_after_checkout_validation` validation phase (so a
		 * failing field blocks checkout before any order is created), and the
		 * sanitize → validate → save pipeline onto `woocommerce_checkout_order_processed`
		 * — which fires AFTER the order is created and saved, so it has a real id and meta
		 * persistence works on BOTH classic and HPOS storage. (Persisting on
		 * `woocommerce_checkout_create_order` runs before the save: on classic storage the
		 * order id is still 0 and the meta is silently dropped.) Also enqueues frontend
		 * assets on `wp_enqueue_scripts` and registers the field-source REST route on
		 * `rest_api_init`. Not gated on `is_checkout()` so the REST route is available
		 * on API requests. Call once during plugin bootstrap.
		 *
		 * Location-provider layer (Task 12, spec D2): also hooks the WC Address
		 * Autocomplete suppression check onto `init` at priority 21 — strictly
		 * AFTER {@see \Woodev\Framework\Shipping\Location\Location_Provider_Registry::collect()}
		 * (hooked at `init:20`), so the provider chain and its countries are
		 * already resolved when {@see self::maybe_suppress_wc_address_providers()}
		 * runs. `init` (not `wp_enqueue_scripts`) is deliberate: WooCommerce reads
		 * the `woocommerce_address_providers` filter from ITS OWN `wp_enqueue_scripts`
		 * callback, so racing registration order on the very same hook would be
		 * fragile; `init` always finishes before `wp_enqueue_scripts` fires.
		 *
		 * @since 1.5.0
		 * @since 2.0.2 Added the `init:21` WC Address Autocomplete suppression hook
		 *              (location-provider layer Task 12).
		 * @since 2.0.2 Listens for `woodev_shipping_pickup_point_selected` so a
		 *              confirmed pickup point promotes an implicit locality —
		 *              issue #518.
		 * @since 2.0.2 Registers this instance in {@see self::$instances} and wires
		 *              {@see self::apply_gateway_coordination()} onto
		 *              `woocommerce_available_payment_gateways` (issue #713).
		 * @since 2.0.2 Also wires {@see self::handle_store_api_order_processed()} onto the block
		 *              checkout's `woocommerce_store_api_checkout_order_processed` — which
		 *              fires none of the classic checkout hooks above (issue #963).
		 * @since 2.0.2 Also wires {@see self::handle_store_api_validate_order()} onto
		 *              `woocommerce_checkout_validate_order_before_payment` (WooCommerce 9.9.0+)
		 *              and {@see self::handle_store_api_update_order_from_request()} onto
		 *              `woocommerce_store_api_checkout_update_order_from_request` (every
		 *              supported version), so the block checkout refuses a pickup method
		 *              without a point (issue #966).
		 * @since 2.0.2 Also wires {@see self::add_location_provenance_to_packages()} onto
		 *              `woocommerce_cart_shipping_packages`, so WooCommerce's rate cache is keyed
		 *              by the customer's chosen locality (SP-11 C-1, #1087).
		 *
		 * @return void
		 */
		public function register(): void {
			self::register_hidden_reason_hooks();
			add_filter( 'woocommerce_checkout_fields', [ $this, 'handle_checkout_fields' ] );
			add_filter( 'woocommerce_states', [ $this, 'inject_states' ] );
			add_action( 'woocommerce_after_checkout_validation', [ $this, 'handle_checkout_process' ] );
			add_action( 'woocommerce_checkout_order_processed', [ $this, 'handle_checkout_order_processed' ], 10, 3 );
			add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'handle_store_api_order_processed' ] );
			add_action( 'woocommerce_checkout_validate_order_before_payment', [ $this, 'handle_store_api_validate_order' ], 10, 2 );
			add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ $this, 'handle_store_api_update_order_from_request' ], 10, 2 );
			add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );
			add_action( 'rest_api_init', [ $this, 'register_rest' ] );
			add_action( 'init', [ $this, 'maybe_suppress_wc_address_providers' ], 21 );
			add_filter( 'woocommerce_checkout_get_value', [ $this, 'handle_checkout_get_value' ], 10, 2 );
			add_action( 'woodev_shipping_pickup_point_selected', [ $this, 'handle_pickup_point_selected' ] );
			add_action( 'woocommerce_calculated_shipping', [ $this, 'handle_calculated_shipping' ] );
			add_action( 'woocommerce_customer_save_address', [ $this, 'handle_customer_save_address' ], 10, 4 );

			self::$instances[] = $this;

			// `[ self::class, 'apply_gateway_coordination' ]` is a STATIC callback: WordPress
			// keys a registered hook callback by `_wp_filter_build_unique_id()`, which for an
			// object callback (`[ $this, ... ]`, used by every OTHER hook above) includes
			// `spl_object_hash( $this )` — a fresh id per instance, so N carrier plugins would
			// register N distinct callbacks and this filter would fire N times for one
			// customer decision. For a `[ ClassName, 'method' ]` callback there is no object,
			// so the id is the same string (`ClassName::method`) every time — WordPress
			// collapses every plugin's registration into the ONE stored callback, and the
			// filter fires exactly once per `apply_filters()` call regardless of plugin count.
			// See {@see self::apply_gateway_coordination()}'s own docblock for why that
			// "exactly once" guarantee matters here (gotcha
			// a-process-static-once-per-request-gate-checks-only-the-first-plugin.md).
			add_filter( 'woocommerce_available_payment_gateways', [ self::class, 'apply_gateway_coordination' ] );
			// Which existing order a Store API request pays; coordination has no other way to know it (#2238).
			// Last, so that it runs the route only when nobody else dispatched it.
			add_filter( 'rest_dispatch_request', [ Foreign_Currency_Payments::class, 'dispatch_rest_request' ], PHP_INT_MAX, 4 );

			// Static for the same reason: one callback however many plugins register (#1087).
			add_filter( 'woocommerce_cart_shipping_packages', [ self::class, 'add_location_provenance_to_packages' ] );

			// Static for the same reason (#1426): ONE live-nonce node however many plugins register.
			add_action( 'wp_footer', [ self::class, 'print_location_nonce_node' ] );
			add_filter( 'woocommerce_update_order_review_fragments', [ self::class, 'inject_location_nonce_fragment' ] );

			// Static for the same reason, and last (priority 999) so it follows every carrier's own
			// checkout write: the order keeps the data of the carrier it was placed with (#1260).
			add_action( 'woocommerce_checkout_order_processed', [ \Woodev\Framework\Shipping\Order\Unchosen_Carrier_Cleaner::class, 'handle_checkout_order_processed' ], 999, 3 );
			add_action( 'woocommerce_store_api_checkout_order_processed', [ \Woodev\Framework\Shipping\Order\Unchosen_Carrier_Cleaner::class, 'handle_store_api_order_processed' ], 999 );

			$this->guard_native_field_conflicts();
		}

		/**
		 * Registers the classic and Store API render paths once for all shipping plugins.
		 * Called by the checkout handler during plugin boot, before checkout rendering hooks fire.
		 * The host plugin must supply get_checkout_handler(): this handler owns checkout support,
		 * so plugins that do not opt into it do not register checkout hint renderers.
		 *
		 * @since 2.0.2
		 * @return void
		 */
		public static function register_hidden_reason_hooks(): void {
			add_action( 'woocommerce_review_order_after_shipping', [ self::class, 'render_hidden_shipping_reasons' ] );
			if ( did_action( 'woocommerce_blocks_loaded' ) ) {
				self::register_hidden_reason_endpoint_data();
			} else {
				add_action( 'woocommerce_blocks_loaded', [ self::class, 'register_hidden_reason_endpoint_data' ] );
			}
			add_action( 'wp_enqueue_scripts', [ self::class, 'enqueue_hidden_reason_script' ] );
		}

		/**
		 * Prints the hidden rate explanations below the classic checkout shipping block.
		 *
		 * @since 2.0.2
		 * @return void
		 */
		public static function render_hidden_shipping_reasons(): void {
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				return;
			}
			$messages = self::hidden_reason_messages();
			if ( empty( $messages ) ) {
				return;
			}
			echo '<tr class="woodev-hidden-shipping-reasons-row"><td colspan="2"><ul class="woocommerce-error woodev-hidden-shipping-reasons" role="status">';
			foreach ( $messages as $message ) {
				echo '<li>' . esc_html( $message ) . '</li>';
			}
			echo '</ul></td></tr>';
		}

		/**
		 * Registers the cart extension payload; its callback returns no reasons to non-admins.
		 *
		 * @since 2.0.2
		 * @return void
		 */
		public static function register_hidden_reason_endpoint_data(): void {
			if ( self::$hidden_reason_endpoint_registered || ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
				return;
			}
			self::$hidden_reason_endpoint_registered = true;
			woocommerce_store_api_register_endpoint_data(
				[
					'endpoint'       => 'cart',
					'namespace'      => self::HIDDEN_REASON_EXTENSION,
					'schema_callback' => static function (): array {
						return [
							'messages' => [
								'type' => 'array',
								'items' => [ 'type' => 'string' ],
								'readonly' => true,
							],
						];
					},
					'data_callback'  => static function (): array {
						return [ 'messages' => current_user_can( 'manage_woocommerce' ) ? self::hidden_reason_messages() : [] ];
					},
					'schema_type'    => 'ARRAY_A',
				]
			);
		}

		/**
		 * Loads the raw-served block checkout renderer for managers only.
		 *
		 * @since 2.0.2
		 * @return void
		 */
		public static function enqueue_hidden_reason_script(): void {
			$has_checkout_block = function_exists( 'has_block' ) && has_block( 'woocommerce/checkout' );
			$block_template_checkout = ! $has_checkout_block
				&& class_exists( Blocks\Checkout_Surface::class )
				&& Blocks\Checkout_Surface::is_block_only();

			if ( ! current_user_can( 'manage_woocommerce' ) || ( ! $has_checkout_block && ! $block_template_checkout )
				|| ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) ) {
				return;
			}
			$path = self::asset_path( 'js/frontend/hidden-shipping-reasons.js' );
			if ( file_exists( $path ) ) {
				wp_enqueue_script( 'woodev-hidden-shipping-reasons', self::asset_url( 'js/frontend/hidden-shipping-reasons.js' ), [ 'wp-data' ], (string) filemtime( $path ), true );
			}
		}

		/**
		 * Returns only safe manager-facing explanation strings, ONE LINE PER REASON.
		 *
		 * The methods that share a reason text are folded into one line that names them by the
		 * instance title the shop gave them («Скрыты: А, Б, В — reason»), so ten hidden methods
		 * never print ten lines (#68). Both the classic hint and the Store API payload read this.
		 *
		 * A reason is listed only while the debug mode of the plugin that reported it is on — the hint reads as a
		 * fault to a merchant who is not an IT person (#68). The reason itself is always in the WooCommerce log.
		 *
		 * @since 2.0.2
		 * @return string[]
		 */
		private static function hidden_reason_messages(): array {
			return self::hidden_reason_lines(
				array_filter(
					\Woodev\Framework\Shipping\Shipping_Method::get_hidden_reasons(),
					[ \Woodev\Framework\Shipping\Shipping_Method::class, 'is_hidden_reason_visible' ]
				)
			);
		}

		/**
		 * Folds manager-facing reasons into one line per reason text, naming the methods that share it. The
		 * checkout hint and the admin order wizard (#1818) word them the same way.
		 *
		 * @internal
		 *
		 * @since 2.1.39
		 *
		 * @param array<int|string, array{title?: string, message?: string}> $reasons Reasons that may be shown.
		 * @return string[]
		 */
		public static function hidden_reason_lines( array $reasons ): array {
			$groups = [];
			foreach ( $reasons as $reason ) {
				$message = trim( (string) ( $reason['message'] ?? '' ) );
				if ( '' === $message ) {
					continue;
				}
				$groups[ $message ] = $groups[ $message ] ?? [];
				$title              = trim( (string) ( $reason['title'] ?? '' ) );
				if ( '' !== $title && ! in_array( $title, $groups[ $message ], true ) ) {
					$groups[ $message ][] = $title;
				}
			}

			$lines = [];
			foreach ( $groups as $message => $titles ) {
				$lines[] = self::hidden_reason_line( (string) $message, $titles );
			}
			return $lines;
		}

		/**
		 * Composes one hint line: the titles, then the plugin's reason text. A reason with no known
		 * title (an entry persisted by an older version) is the bare reason.
		 *
		 * @param string   $message Reason text, owned by the plugin.
		 * @param string[] $titles  Distinct instance titles that share it.
		 * @return string
		 */
		private static function hidden_reason_line( string $message, array $titles ): string {
			if ( [] === $titles ) {
				return $message;
			}

			$names = implode(
				', ',
				array_map(
					static function ( string $title ): string {
						return '«' . $title . '»';
					},
					$titles
				)
			);

			return count( $titles ) > 1
				/* translators: 1: titles of the hidden shipping methods, 2: why they have no rate */
				? sprintf( __( 'Скрыты: %1$s — %2$s', 'woodev-plugin-framework' ), $names, $message )
				/* translators: 1: title of the hidden shipping method, 2: why it has no rate */
				: sprintf( __( 'Скрыт: %1$s — %2$s', 'woodev-plugin-framework' ), $names, $message );
		}

		/**
		 * Blanks WooCommerce's `*` "no state" sentinel for fields this layer manages.
		 *
		 * `woocommerce_default_country` is stored as `COUNTRY:STATE`, and a merchant who
		 * picked a country without naming a state gets `RU:*`. WooCommerce parses that into
		 * the customer's default state, so `WC_Checkout::get_value( 'shipping_state' )`
		 * returns the literal `*`.
		 *
		 * Natively this is invisible: WC renders a state field as a `<select>`, and `*` simply
		 * matches no option. A field this layer manages is a text `<input>`, so the sentinel
		 * becomes a visible value — the customer opens checkout and finds `*` sitting in
		 * «Регион», and it would be submitted and persisted as if they had typed it.
		 *
		 * Scoped deliberately narrowly: only fields this handler manages, and only the exact
		 * one-character sentinel. A legitimate value is never `*` — it is WooCommerce's own
		 * wildcard, not a place name.
		 *
		 * City mode also blanks a delivery City / street / postcode saved for a place it does not
		 * list ({@see self::is_rejected_city_prefill()}).
		 *
		 * @internal
		 *
		 * @since 2.0.2
		 * @since 2.0.26 Blanks a city-mode-rejected prefill.
		 *
		 * @param string|null $value the value WooCommerce resolved
		 * @param string      $input the field id being resolved
		 *
		 * @return string|null
		 */
		public function handle_checkout_get_value( $value, $input ) {

			// `woocommerce_checkout_get_value` is a SHORT-CIRCUIT filter, not a post-filter:
			// WC_Checkout::get_value() applies it with `null` BEFORE resolving anything, and
			// uses the callback's answer only when it is not null. So a callback that waits to
			// be handed the resolved value is never handed anything — it must resolve the value
			// itself, and return null to mean "carry on, WC".
			if ( null !== $value ) {
				return $value;
			}

			if ( $this->is_rejected_city_prefill( (string) $input ) ) {
				return '';
			}

			$fields = $this->effective_fields();

			if ( ! isset( $fields[ $input ] ) ) {
				return $value;
			}

			$customer = $this->wc_customer();
			$getter   = 'get_' . $input;

			if ( ! is_object( $customer ) || ! is_callable( [ $customer, $getter ] ) ) {
				return $value;
			}

			// Short-circuit ONLY for the sentinel; every other value is left to WC's own
			// resolution, so this filter cannot drift away from WC's behaviour over time.
			return '*' === $customer->{$getter}() ? '' : $value;
		}

		/**
		 * Whether `$input` is the City, street or postcode of the delivery section that city mode
		 * shows empty: WooCommerce would prefill it from a saved city that names none of the listed
		 * places (range-shipping city mode spec §4.4 — a returning customer's Тула).
		 *
		 * Judged against the places of the section's OWN country: a saved city in a country
		 * without listed places is left alone — city mode does not apply there (spec §4.2).
		 *
		 * The checkout view only: the customer's stored address is never edited, and nothing is
		 * refused at submit. The payer's billing address stays as saved while the order ships to
		 * a separate shipping address (K6).
		 *
		 * @since 2.0.26
		 * @since 2.0.26 Per country.
		 *
		 * @param string $input The field id WooCommerce resolves.
		 *
		 * @return bool
		 */
		private function is_rejected_city_prefill( string $input ): bool {
			if ( 1 !== preg_match( '/^(billing|shipping)_(?:city|address_1|postcode)$/', $input, $matches ) ) {
				return false;
			}

			$section = $matches[1];
			$service = $this->location_service();

			if ( ! $service->is_active() || ! $service->has_settlement_choices() || $section !== $this->classic_checkout_default_target() ) {
				return false;
			}

			$customer       = $this->wc_customer();
			$city_getter    = 'get_' . $section . '_city';
			$country_getter = 'get_' . $section . '_country';

			if ( ! is_object( $customer ) || ! is_callable( [ $customer, $city_getter ] ) || ! is_callable( [ $customer, $country_getter ] ) ) {
				return false;
			}

			// An empty saved country is shown as the store's default country, so that is the one judged.
			$country = strtoupper( trim( (string) $customer->{$country_getter}() ) );

			if ( '' === $country ) {
				$country = $service->resolve_default_country();
			}

			if ( ! $service->has_settlement_choices_for( $country ) ) {
				return false;
			}

			$city = trim( (string) $customer->{$city_getter}() );

			return '' !== $city && ! $service->names_listed_settlement( $city, $country );
		}

		/**
		 * A confirmed pickup point answers the "please choose your locality"
		 * prompt the address lock exists to be (issue #518).
		 *
		 * The store's default-locality policy can seed a locality for a customer
		 * who picked nothing. Spec §4.6/D11 says such an implicit record must not
		 * suppress that prompt, so {@see \Woodev\Framework\Shipping\Location\Location_Service}
		 * keeps it flagged and the checkout keeps the address field locked. The
		 * pickup map, however, mounts on that same locality and lets the customer
		 * choose a point INSIDE it — and then writes the point's address into the
		 * field that is still locked. A disabled input is not serialized, so
		 * WooCommerce refuses the order for an empty required field while the
		 * customer is looking at an address sitting in it, with nothing on screen
		 * pointing at the locality as the cause.
		 *
		 * Choosing a point is evidence the locality is right, so the prompt has
		 * been answered even though the locality field was never touched — the
		 * operator settled that reading in s92. Promoting the record here is what
		 * makes it true SERVER-side: the browser lifts its own lock as well, but a
		 * local-only flip would be undone by the next page load, which re-reads
		 * `implicit` from the server.
		 *
		 * Hooked rather than called from the pickup controller so the location
		 * layer stays the only writer of its own record — and so a plugin can
		 * reach the same seam.
		 *
		 * Fires only for an ALLOWED selection: the action itself is gated on the
		 * post-filter verdict (see {@see \Woodev\Framework\Shipping\Rest_Api\Pickup_Controller::handle_select_request()}),
		 * so a point a domain filter refused never promotes anything.
		 *
		 * @internal
		 *
		 * @since 2.0.2
		 *
		 * @return void
		 */
		public function handle_pickup_point_selected(): void {
			$this->location_service()->promote_customer_record_to_explicit();
		}

		/**
		 * The WooCommerce customer object, or null when WooCommerce is unavailable.
		 *
		 * A seam, deliberately, rather than a bare `WC()` call: mocking the `WC` function with
		 * Brain Monkey DEFINES it globally and PHP cannot un-define it, so it leaks into every
		 * later test in the process and breaks the ones that assert WooCommerce is ABSENT
		 * (gotcha `brain-monkey-function-pollution`). Overriding a method costs a subclass and
		 * pollutes nothing — the same reason {@see self::wc_country_codes()} exists.
		 *
		 * Card #147 audit: this method's only caller,
		 * {@see self::handle_checkout_get_value()}, is hooked on `woocommerce_checkout_get_value`
		 * — a `WC_Checkout::get_value()` filter applied from classic checkout field
		 * rendering (`woocommerce_form_field()`), never from the block/Store-API
		 * checkout (see {@see Checkout_Handler::current_country()}'s own docblock for
		 * the rig-measured proof that this codebase's block checkout does not consult
		 * classic-checkout instruments). Reachable only inside `is_request( 'frontend' )`,
		 * where `WC()->customer` is guaranteed already initialized — `null` here is a
		 * unit-test-only path, not a REST/GET degradation.
		 *
		 * @since 2.0.2
		 *
		 * @return object|null
		 */
		protected function wc_customer() {

			if ( ! function_exists( 'WC' ) ) {
				return null;
			}

			$wc = WC();

			return is_object( $wc ) && isset( $wc->customer ) ? $wc->customer : null;
		}

		/**
		 * WC Address Autocomplete arbitration — the server-side half (location-provider
		 * layer Task 12, spec D2).
		 *
		 * WooCommerce's own Address Autocomplete feature (option
		 * `woocommerce_address_autocomplete_enabled` + providers via the
		 * `woocommerce_address_providers` filter, since WC 9.9.0) arbitrates
		 * per-country client-side; see gotcha
		 * `wc-address-autocomplete-hosts-only-address1-and-flattens-identity` for the
		 * full measurement this rests on. When our own layer already covers EVERY
		 * country the store sells to, there is nothing left for WC's autocomplete to
		 * usefully do, and the two would otherwise fight over the same address
		 * fields — so this applies the documented full kill: filters
		 * `woocommerce_address_providers` down to an empty array at `PHP_INT_MAX`,
		 * which is WC's own suggested lever for turning the feature off entirely
		 * (their script enqueue check short-circuits on an empty provider list, so
		 * this covers classic AND block checkouts alike — both read the SAME
		 * `AddressProviderController`).
		 *
		 * A MIXED-country store — one selling to at least one country our provider
		 * chain does not cover — must NOT get the full kill: that would silently take
		 * away WC's autocomplete for the countries we do not serve. In that case (and
		 * whenever the layer is inactive, or the selling-country set cannot be
		 * determined at all) this method does nothing — the filter is left completely
		 * untouched, not merely made to return its input unchanged. The client-side
		 * half of this same arbitration (a per-country wrap of WC's OWN provider
		 * registry, for exactly this mixed-country case) lives in
		 * `location-cascade.js`.
		 *
		 * @internal Hooked to `init` (priority 21) by {@see self::register()}.
		 *
		 * @since 2.0.2
		 *
		 * @return void
		 */
		public function maybe_suppress_wc_address_providers(): void {
			if ( ! $this->location_service()->is_active() ) {
				return;
			}

			$selling_countries = $this->wc_selling_country_codes();

			if ( [] === $selling_countries ) {
				return;
			}

			$supported_countries = $this->location_service()->get_supported_countries();

			foreach ( $selling_countries as $country ) {
				if ( ! in_array( $country, $supported_countries, true ) ) {
					return;
				}
			}

			add_filter( 'woocommerce_address_providers', '__return_empty_array', PHP_INT_MAX );
		}

		/**
		 * Injects a takeover STATE field's source options as WooCommerce native states.
		 *
		 * For a field whose id is a WC state field (`*_state`) that declares a `source` +
		 * `takeover_condition`, this registers the source's options as the country's states for
		 * every country where the takeover condition holds. WooCommerce then renders the field
		 * as a native `<select>` and persists the chosen value in the session — so the region
		 * survives `update_checkout` with NO client-side DOM surgery (the fragile approach this
		 * replaces). Non-state takeover fields (e.g. a city autocomplete) are still enhanced on
		 * the client, since "city" is not a WooCommerce concept.
		 *
		 * Two contract constraints follow from `woocommerce_states` being keyed by COUNTRY, not
		 * by field:
		 *
		 * 1. **Empty source → WooCommerce's own states are kept.** When the takeover condition
		 *    holds but the source yields no options (an unserved country, or a transient carrier
		 *    API failure), the country is left untouched rather than overwritten. Writing an empty
		 *    array would tell WooCommerce "this country has no states at all" and it would HIDE
		 *    the region field entirely — a far worse checkout than falling back to WC's list.
		 * 2. **One state source per country.** Two state descriptors (e.g. `billing_state` and
		 *    `shipping_state`) that take over the same country must resolve to the same options,
		 *    because only one option set can be registered for that country. Two NON-EMPTY sets
		 *    that disagree are a plugin bug: the first one wins and `_doing_it_wrong()` reports
		 *    the conflict rather than letting the last descriptor silently overwrite it. An EMPTY
		 *    result is deliberately NOT treated as a conflicting opinion — per rule 1 it means
		 *    "this source has nothing for this country", which is indistinguishable from a
		 *    transient carrier API failure, so warning on it would fire falsely at runtime on a
		 *    live checkout rather than flagging a real coding mistake.
		 *
		 * @internal
		 *
		 * @since 2.0.2
		 *
		 * @param array<string, array<string, string>> $states WC states keyed by country code
		 *
		 * @return array<string, array<string, string>>
		 */
		public function inject_states( $states ): array {
			$states    = is_array( $states ) ? $states : [];
			$countries = $this->wc_country_codes();
			$injected  = [];

			foreach ( $this->fields->get_fields() as $id => $field ) {
				$condition = $field['takeover_condition'] ?? null;
				$source    = $field['source'] ?? null;

				if ( '_state' !== substr( $id, -6 ) || null === $condition || ! is_callable( $source ) ) {
					continue;
				}

				foreach ( $countries as $code ) {
					if ( ! (bool) $condition( [ 'country' => (string) $code ] ) ) {
						continue;
					}

					$options = [];

					foreach ( (array) $source( [ 'country' => (string) $code ] ) as $item ) {
						if ( is_array( $item ) && isset( $item['value'], $item['label'] ) ) {
							$options[ (string) $item['value'] ] = (string) $item['label'];
						}
					}

					if ( [] === $options ) {
						continue;
					}

					$code = (string) $code;

					if ( isset( $injected[ $code ] ) && $injected[ $code ] !== $options ) {
						_doing_it_wrong(
							__METHOD__,
							sprintf(
								"checkout field '%s' registers a different region set for country '%s'; a country can only have one state source, so this registration is ignored",
								$id,
								$code
							),
							'2.0.2'
						);

						continue;
					}

					$injected[ $code ] = $options;
					$states[ $code ]   = $options;
				}
			}

			return $states;
		}

		/**
		 * Returns the plugin token that identifies this handler.
		 *
		 * Exposes the constructor-injected `$hook_prefix` as a stable public accessor.
		 * Used to namespace the JS config global and the REST route plugin-id segment.
		 * Falls back to `'shipping'` when the prefix was left empty (anonymous handler).
		 *
		 * @since 2.0.2
		 *
		 * @return string
		 */
		public function plugin_id(): string {
			return '' !== $this->hook_prefix ? $this->hook_prefix : 'shipping';
		}

		/**
		 * Returns a JS-identifier-safe version of the plugin id.
		 *
		 * Used as the suffix in the `woodev_checkout_field_config_{suffix}` global name
		 * so the name is always a valid JS identifier regardless of what the plugin
		 * supplies as its id token.
		 *
		 * COLLAPSING IS THE BUG THIS GUARDS (issue #142). Replacing every character outside
		 * `[a-z0-9_]` with `_` is not injective: `carrier-a`, `carrier.a` and `carrier_a` all
		 * produce `carrier_a`, so two shipping plugins with ids that near on one checkout page
		 * share ONE config global and the second `wp_localize_script()` silently overwrites
		 * the first's field descriptors and REST endpoint. An id that already is a valid
		 * identifier is returned untouched (the common case keeps a readable name); only a
		 * REWRITTEN id pays for a short digest of the original, which is what keeps two
		 * different originals on two different suffixes.
		 *
		 * The suffix is never read by the browser as a literal — `checkout-field-classic.js`
		 * discovers configs by scanning `window` for the `woodev_checkout_field_config_`
		 * PREFIX — so its exact spelling is a framework-internal detail, not a contract.
		 * Mirrored, deliberately, in
		 * {@see \Woodev\Framework\Shipping\Pickup\Pickup_Handler::config_object_suffix()},
		 * which carries the longer version of this note; change one and look at the other.
		 *
		 * @since 2.0.2
		 *
		 * @return string
		 */
		public function config_object_suffix(): string {
			$plugin_id = $this->plugin_id();
			$sanitized = (string) preg_replace( '/[^a-z0-9_]/i', '_', $plugin_id );

			return $sanitized === $plugin_id
				? $sanitized
				: $sanitized . '_' . substr( md5( $plugin_id ), 0, 8 );
		}

		/**
		 * Enqueues the checkout-field store and classic adapter scripts.
		 *
		 * Only runs on the checkout page and only when there is at least one managed
		 * field. Localizes the full JS config (field descriptors, REST endpoint, nonce,
		 * takeover map, i18n strings) onto the classic adapter handle so it can
		 * bootstrap without any inline PHP.
		 *
		 * Location-provider layer (Task 9): the SAME config object also carries the
		 * `location` block (via the {@see Checkout_Config} constructor's
		 * `$location_service` collaborator) — one config object, one enqueue path.
		 * When that block is present, ALSO enqueues the Task 10/11 client scripts
		 * (`location-typeahead.js`, `location-cascade.js`) and the typeahead's own
		 * suggestion-listbox stylesheet (`location.css`) — but ONLY when their files
		 * actually exist on disk ({@see self::enqueue_script_if_built()} /
		 * {@see self::enqueue_style_if_built()}): those files ship in a later PR
		 * block (PR-C), so this handler is wired now with a guard that can never
		 * 404, and needs zero further code changes once the files land.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Enqueues the location-provider client scripts, guarded on
		 *              their files existing on disk (location-provider layer Task 9).
		 * @since 2.0.2 Also enqueues `location.css`, the typeahead listbox's own
		 *              theme-resistant styles, under the same guard.
		 * @since 2.0.2 Also enqueues `location-select-modes.js` (Task 13; spec D7), the
		 *              `related-list`/`ajax-select2` renderer registry — same guard, declared
		 *              as a dependency of `woodev-location-cascade` so it always registers
		 *              before the cascade's own boot pass reads it.
		 * @since 2.0.2 Builds the localized config from {@see self::effective_fields()}
		 *              rather than the raw {@see Checkout_Fields} instance, so a
		 *              Location-Provider field's Rule 7b fan-out reaches the browser
		 *              config under the same id(s)/section(s) it attaches to server-side
		 *              (issue #458).
		 * @since 2.0.2 Enqueued nothing on a page that renders only the Checkout block, and the
		 *              phone mask followed the same current-page answer (SP-11 C-1, #1087).
		 * @since 2.1.9 Enqueues on every `is_checkout()` page again, block content or not: a theme
		 *              can draw the classic form over a page whose content holds the Checkout
		 *              block, and the scripts are inert on a real block checkout (#1538).
		 *
		 * @return void
		 */
		public function enqueue_assets(): void {

			if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
				$this->enqueue_cart_assets();
				$this->enqueue_account_assets();

				return;
			}

			// #1538: a checkout page is NOT skipped just because its content holds the Checkout
			// block. A theme can draw the classic checkout form over such a page (the content is
			// never rendered, `form.checkout` is), and `wp_enqueue_scripts` runs before the body,
			// so nothing can tell the two apart here. The classic adapters are inert without
			// `form.checkout` — they only look up classic field ids and `#shipping_method`, none of
			// which a block checkout has (its locality chooser is the React inner block
			// Blocks\Locality_Blocks) — so loading them on a real block checkout costs a request,
			// not a double mount. A page that is not `is_checkout()` (another page carrying the
			// block) still gets nothing, above. Cart (#331) and My Account (#332) keep their own paths.
			if ( [] === $this->fields->get_fields() ) {
				return;
			}

			$store_path   = self::asset_path( 'js/frontend/checkout-field-store.js' );
			$classic_path = self::asset_path( 'js/frontend/checkout-field-classic.js' );

			wp_enqueue_script(
				'woodev-checkout-field-store',
				self::asset_url( 'js/frontend/checkout-field-store.js' ),
				[],
				file_exists( $store_path ) ? (string) filemtime( $store_path ) : (string) \Woodev_Plugin::VERSION,
				true
			);

			wp_enqueue_script(
				'woodev-checkout-field-classic',
				self::asset_url( 'js/frontend/checkout-field-classic.js' ),
				[ 'jquery', 'selectWoo', 'woodev-checkout-field-store' ],
				file_exists( $classic_path ) ? (string) filemtime( $classic_path ) : (string) \Woodev_Plugin::VERSION,
				true
			);

			// Checkout field policy (Task 6, issue #362): store-level, reached through
			// the tab singleton rather than constructed here — its availability rules
			// must not be computed twice with a different answer than the «Поля»
			// section itself uses. Card #503's phone-mask config (below) reads the
			// SAME instance for the identical reason.
			$field_settings = \Woodev\Framework\Shipping\Settings\Shipping_Settings_Tab::instance()->get_field_settings();

			$config          = ( new Checkout_Config(
				$this->plugin_id(),
				rtrim( rest_url( 'woodev/v1' ), '/' ),
				wp_create_nonce( 'wp_rest' ),
				$this->wc_country_codes(),
				$this->location_service(),
				$field_settings
			) )->build( Checkout_Fields::from_array( array_values( $this->cart_effective_fields() ) ) );
			// No `required` string here any more (#274): the client no longer renders an
			// inline «Заполните обязательное поле.» under the field or under the pickup
			// trigger — none of СДЭК/Яндекс/Почта does, and a blocked control needs no
			// caption. The disabled «Оформить заказ» button is the signal; WooCommerce
			// still says its own piece on submit.
			$config['i18n']  = [
				'placeholder' => $this->placeholder_label(),
			];

			if ( isset( $config['location'] ) ) {
				$typeahead_built = $this->enqueue_script_if_built( 'woodev-location-typeahead', 'js/frontend/location-typeahead.js', [] );

				// Task 13's `related-list`/`ajax-select2` renderers (spec D7) — depends on
				// `selectWoo`, the SAME WC-bundled select2 handle `woodev-checkout-field-classic`
				// already requires, because select2 can only enhance a real `<select>` (see the
				// file's own SELECT2 IS OPTIONAL AT RUNTIME section). Declared as a dependency of
				// `woodev-location-cascade` below (never the reverse) so its own registration onto
				// `window.WoodevLocationRenderers` has always already run by the time the cascade's
				// `boot()` calls `attachAll()` — the cascade never imports this file directly (spec
				// D7: "mode is presentation... the cascade must not know which renderer a field
				// uses"), it only reads the registry that file populates.
				// `wc-country-select` (issue #526) is NOT needed for behaviour — it is needed for
				// the `wc_country_select_params` object WooCommerce localizes ONTO that handle.
				// `select2LanguageFor()` in the JS reads it to source select2's own UI messages
				// («No results found», «Please enter 2 or more characters», …) from WooCommerce's
				// already-translated strings instead of leaving select2 on its built-in English.
				// Declaring the dependency is what guarantees both that the handle is enqueued at
				// all and that its `wp_localize_script` output is printed BEFORE this file runs.
				// WooCommerce itself already pulls `wc-country-select` in as a dependency of
				// `wc-checkout`, so on the classic checkout this adds no second request — but this
				// file is also enqueued on surfaces that are not the checkout, where it would
				// otherwise be missing (verified against `WC_Frontend_Scripts::get_script_data()`,
				// `case 'wc-country-select'`, in the rig's `woocommerce.latest-stable`).
				$select_modes_built = $this->enqueue_script_if_built(
					'woodev-location-select-modes',
					'js/frontend/location-select-modes.js',
					[ 'jquery', 'selectWoo', 'wc-country-select' ]
				);

				$this->enqueue_script_if_built(
					'woodev-location-cascade',
					'js/frontend/location-cascade.js',
					array_values(
						array_filter(
							[
								'jquery',
								'woodev-checkout-field-store',
								'woodev-checkout-field-classic',
								$typeahead_built ? 'woodev-location-typeahead' : null,
								$select_modes_built ? 'woodev-location-select-modes' : null,
							]
						)
					)
				);

				// The typeahead's own suggestion-listbox stylesheet — same guard, same PR-C
				// "wired now, lands with zero code changes once the file exists" discipline as
				// the two scripts above (see `enqueue_script_if_built()`'s own docblock).
				$this->enqueue_style_if_built( 'woodev-location-styles', 'css/frontend/location.css', [] );
			}

			// Card #503: the phone-input mask. Its config rides inside this SAME `$config`
			// object rather than a second `wp_localize_script()` call — `phone-mask.js`
			// discovers it by the same `woodev_checkout_field_config_` PREFIX scan
			// `checkout-field-classic.js` already uses. The script is enqueued only when
			// the merchant turned the option on — «Не использовать» (the default) means
			// zero extra request. On a block checkout (#1538) it is inert: it only looks
			// up the classic `#billing_phone` / `#shipping_phone`.
			$config['phone_mask'] = $field_settings->get_phone_mask_config();

			if ( 'off' !== $config['phone_mask']['mode'] ) {
				// Card #503 round 2 (the IMask rewrite): IMask (MIT, https://imask.js.org),
				// VENDORED rather than CDN-loaded — a shop's checkout must not depend on a
				// third-party host — with no build step at this layer. Its own handle so
				// `phone-mask.js` can depend on it for load order.
				//
				// Card #704: the vendored file is GENERATED from the `imask` devDependency
				// (`npm run generate:imask`), so `package.json` is the single source of the
				// version and Dependabot can see it. This string must equal that version;
				// `npm run lint:imask` fails the build when the two drift, which is why the
				// old "remember to update both places by hand" note is gone.
				wp_enqueue_script(
					'woodev-imask',
					self::asset_url( 'js/vendor/imask.min.js' ),
					[],
					'7.6.1',
					true
				);

				$mask_path = self::asset_path( 'js/frontend/phone-mask.js' );

				wp_enqueue_script(
					'woodev-phone-mask',
					self::asset_url( 'js/frontend/phone-mask.js' ),
					// Depends on `woodev-checkout-field-classic` purely for LOAD ORDER: WP prints
					// a handle's `wp_localize_script()` data immediately before that handle's own
					// `<script>` tag, so by the time this file runs, `window.woodev_checkout_field_config_*`
					// is already on `window` — the same guarantee `location-select-modes.js` relies
					// on for `wc_country_select_params` (see the comment on that enqueue above).
					// `woodev-imask` is the masking engine itself (see above).
					[ 'jquery', 'woodev-checkout-field-classic', 'woodev-imask' ],
					file_exists( $mask_path ) ? (string) filemtime( $mask_path ) : (string) \Woodev_Plugin::VERSION,
					true
				);
			}

			wp_localize_script(
				'woodev-checkout-field-classic',
				'woodev_checkout_field_config_' . $this->config_object_suffix(),
				$config
			);
		}

		private function enqueue_cart_assets(): void {
			if ( ! function_exists( 'is_cart' ) || ! is_cart() ) {
				return;
			}

			if ( class_exists( '\\Woodev_Blocks_Handler' ) && \Woodev_Blocks_Handler::is_cart_block_in_use() ) {
				return;
			}

			$service = $this->location_service();

			if ( ! $service->is_active() ) {
				return;
			}

			$fields = $this->cart_calculator_fields();

			if ( [] === $fields ) {
				return;
			}

			$config = ( new Checkout_Config(
				$this->plugin_id(),
				rtrim( rest_url( 'woodev/v1' ), '/' ),
				wp_create_nonce( 'wp_rest' ),
				$this->wc_country_codes(),
				$service,
				null
			) )->build( Checkout_Fields::from_array( array_values( $fields ) ) );

			if ( ! isset( $config['location'] ) ) {
				return;
			}

			// Re-key onto the ids the calculator template renders.
			$calc_fields = [];

			foreach ( $config['fields'] as $id => $descriptor ) {
				$calc_id               = 'calc_' . $id;
				$descriptor['id']      = $calc_id;
				$calc_fields[ $calc_id ] = $descriptor;
			}

			$config['fields']            = $calc_fields;
			$config['takeover']          = [];
			$config['pickup_method_ids'] = [];
			$config['context']           = 'cart';

			$this->enqueue_location_client( $config );
		}

		/**
		 * Enqueues the location suggestion layer for the CLASSIC My Account address forms
		 * (`/my-account/edit-address/billing/` and `/shipping/`, issue #332).
		 *
		 * The forms render WooCommerce's own `billing_*` / `shipping_*` fields under their
		 * checkout ids, so the field descriptors keep those ids — only the ONE section the
		 * page edits is described (the other form is a different page). The config is
		 * marked `context: 'account'` plus `accountSection`, so the cascade treats that
		 * section as the active one and WooCommerce's same-value `change` churn as
		 * no-ops (same seam as the cart's). No pickup layer, no takeover and no phone mask:
		 * the account forms hold an address TEXT, not a delivery choice.
		 *
		 * City mode restricts the checkout only, so the config is built with it suspended
		 * ({@see \Woodev\Framework\Shipping\Location\Location_Service::without_settlement_choices()}):
		 * the account form keeps the unrestricted picker (range-shipping city mode spec §1).
		 *
		 * @since 2.0.2
		 * @since 2.0.26 Built with city mode suspended.
		 *
		 * @return void
		 */
		private function enqueue_account_assets(): void {
			$section = $this->account_address_section();

			// The endpoint is login-gated by WooCommerce, but a saved address is only meaningful
			// for a signed-in customer — no assets are ever served to a guest.
			if ( '' === $section || ! is_user_logged_in() ) {
				return;
			}

			$service = $this->location_service();

			if ( ! $service->is_active() ) {
				return;
			}

			$fields = $this->account_form_fields( $section );

			if ( [] === $fields ) {
				return;
			}

			$config = \Woodev\Framework\Shipping\Location\Location_Service::without_settlement_choices(
				fn() => $this->account_config( $service, $fields, $section )
			);

			if ( null === $config ) {
				return;
			}

			$this->enqueue_location_client( $config );
		}

		/**
		 * Builds the My Account form's client config, or null when it carries no location block.
		 *
		 * @since 2.0.26
		 *
		 * @param \Woodev\Framework\Shipping\Location\Location_Service $service The active location service.
		 * @param array<string, array<string, mixed>>                  $fields  The section's field descriptors.
		 * @param string                                               $section `billing` or `shipping`.
		 *
		 * @return array<string, mixed>|null
		 */
		private function account_config( \Woodev\Framework\Shipping\Location\Location_Service $service, array $fields, string $section ): ?array {
			$config = ( new Checkout_Config(
				$this->plugin_id(),
				rtrim( rest_url( 'woodev/v1' ), '/' ),
				wp_create_nonce( 'wp_rest' ),
				$this->wc_country_codes(),
				$service,
				null
			) )->build( Checkout_Fields::from_array( array_values( $fields ) ) );

			if ( ! isset( $config['location'] ) ) {
				return null;
			}

			$config['takeover']          = [];
			$config['pickup_method_ids'] = [];
			$config['context']           = 'account';
			$config['accountSection']    = $section;

			$config['location'] = $this->account_location_block( $config['location'], $section );

			return $config;
		}

		protected function account_address_section(): string {
			$raw = $this->account_edit_address_slug();

			if ( '' === $raw ) {
				return '';
			}

			$slug = sanitize_title( $raw );

			$type = function_exists( 'wc_edit_address_i18n' ) ? (string) wc_edit_address_i18n( $slug, true ) : $slug;

			return in_array( $type, [ 'billing', 'shipping' ], true ) ? $type : '';
		}

		/**
		 * The `edit-address` endpoint value of the current request (`'billing'`, `'shipping'`,
		 * a translated slug), or `''` when this is not the edit-address endpoint or the
		 * overview. A seam, like {@see self::wc_customer()}: it keeps the WooCommerce
		 * conditionals out of the unit tests' function table (gotcha
		 * `brain-monkey-function-pollution`).
		 *
		 * @since 2.0.2
		 *
		 * @return string
		 */
		protected function account_edit_address_slug(): string {
			if ( ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( 'edit-address' ) ) {
				return '';
			}

			return (string) get_query_var( 'edit-address' );
		}

		/**
		 * The location fields the My Account `$section` form can host: every location-level
		 * field the checkout attaches to that section ({@see self::effective_fields()}),
		 * under the same `billing_*` / `shipping_*` id the form renders.
		 *
		 * @since 2.0.2
		 *
		 * @param string $section `'billing'` or `'shipping'`.
		 *
		 * @return array<string, array<string, mixed>>
		 */
		private function account_form_fields( string $section ): array {
			$out = [];

			foreach ( $this->effective_fields() as $id => $field ) {
				if (
					'location' !== ( $field['source_kind'] ?? null )
					|| 0 !== strpos( (string) $id, $section . '_' )
					|| ! in_array( $field['location_level'] ?? null, [ 'region', 'settlement', 'address' ], true )
				) {
					continue;
				}

				$out[ $id ] = $field;
			}

			return $out;
		}

		/**
		 * Adapts the config's `location` block to an address FORM that carries its own saved
		 * text (issue #332).
		 *
		 * The checkout fills its fields FROM the stored record; the account form shows what
		 * WooCommerce saved in user meta, and that text wins. So the stored record only
		 * scopes this form while the form's own saved city still names it — otherwise (a
		 * blank form, another city, a record the provider no longer serves — #333) the form
		 * starts record-free and degrades to plain fields holding the saved text. A merchant's
		 * default locality is never offered here: it would pre-fill an address the customer
		 * then saves as their own.
		 *
		 * @since 2.0.2
		 *
		 * @param array<string, mixed> $location The built `location` block.
		 * @param string               $section  `'billing'` or `'shipping'`.
		 *
		 * @return array<string, mixed>
		 */
		private function account_location_block( array $location, string $section ): array {
			$location['defaultLocality'] = null;

			$customer = $this->wc_customer();
			$getter   = 'get_' . $section . '_city';
			$saved    = is_object( $customer ) && is_callable( [ $customer, $getter ] ) ? (string) $customer->$getter() : '';
			$record   = $this->location_service()->get_customer_record_at( 'settlement' );

			if ( null !== $record && $this->city_names_record( $saved, $record ) ) {
				return $location;
			}

			$location['current']  = null;
			$location['chain']    = [];
			$location['implicit'] = false;

			return $location;
		}

		/**
		 * Enqueues the location client scripts and stylesheet for a NON-checkout page and
		 * localizes `$config` onto the cascade — the shared tail of the cart (#331) and My
		 * Account (#332) enqueue paths. Loads only the location client: the checkout-field
		 * adapter, pickup button/modal and phone mask are never part of it.
		 *
		 * @since 2.0.2
		 *
		 * @param array<string, mixed> $config The built, context-marked config.
		 *
		 * @return void
		 */
		private function enqueue_location_client( array $config ): void {
			$typeahead_built = $this->enqueue_script_if_built( 'woodev-location-typeahead', 'js/frontend/location-typeahead.js', [] );

			$select_modes_built = $this->enqueue_script_if_built(
				'woodev-location-select-modes',
				'js/frontend/location-select-modes.js',
				[ 'jquery', 'selectWoo', 'wc-country-select' ]
			);

			wp_enqueue_script(
				'woodev-checkout-field-store',
				self::asset_url( 'js/frontend/checkout-field-store.js' ),
				[],
				self::asset_version( self::asset_path( 'js/frontend/checkout-field-store.js' ) ),
				true
			);

			$cascade_built = $this->enqueue_script_if_built(
				'woodev-location-cascade',
				'js/frontend/location-cascade.js',
				array_values(
					array_filter(
						[
							'jquery',
							'woodev-checkout-field-store',
							$typeahead_built ? 'woodev-location-typeahead' : null,
							$select_modes_built ? 'woodev-location-select-modes' : null,
						]
					)
				)
			);

			if ( ! $cascade_built ) {
				return;
			}

			$this->enqueue_style_if_built( 'woodev-location-styles', 'css/frontend/location.css', [] );

			wp_localize_script(
				'woodev-location-cascade',
				'woodev_checkout_field_config_' . $this->config_object_suffix(),
				$config
			);
		}

		/**
		 * The location fields the classic cart calculator can host: the region and settlement
		 * level fields, as `shipping_*` section variants (the calculator is the shipping
		 * address), keyed by the checkout-style id the config builder expects. The address
		 * level has no calculator field and is left out.
		 *
		 * @since 2.0.2
		 *
		 * @return array<string, array<string, mixed>>
		 */
		private function cart_calculator_fields(): array {
			$out = [];

			foreach ( $this->fields->get_fields() as $id => $field ) {
				if ( 'location' !== ( $field['source_kind'] ?? null ) || ! in_array( $field['location_level'] ?? null, [ 'region', 'settlement' ], true ) ) {
					continue;
				}

				$variant_id = 'shipping_' . self::strip_address_prefix( $id );

				if ( isset( $out[ $variant_id ] ) ) {
					continue;
				}

				$field['id']         = $variant_id;
				$field['section']    = 'shipping';
				$out[ $variant_id ]  = $field;
			}

			return $out;
		}

		/**
		 * Keeps the stored customer locality consistent with the address the classic cart's
		 * shipping calculator just saved (issues #331, #1368).
		 *
		 * WooCommerce's calculator writes the SHIPPING address, and copies it to billing only for
		 * a customer with no billing first name. When the classic checkout ships to billing by
		 * default (`billing_only`, or `billing` with the «ship to a different address» checkbox
		 * unchecked — {@see self::classic_checkout_default_target()}) it reads billing, so a
		 * customer with an earlier order would land there on the OLD city while the record they
		 * just picked names the new one, and {@see self::guard_custom_settlement()} would refuse
		 * the order. So in that case the calculator's address is written to billing, the address
		 * that IS the delivery destination, and the stored record is judged against THAT
		 * address. The judgement itself is untouched: a record that does not name the delivery
		 * city is still forgotten. A store whose checkbox is checked by default (`shipping`)
		 * keeps today's behaviour.
		 *
		 * @since 2.0.6
		 *
		 * @internal
		 *
		 * @return void
		 */
		public function handle_calculated_shipping(): void {
			$customer = $this->wc_customer();

			if ( ! is_object( $customer ) || ! is_callable( [ $customer, 'get_shipping_city' ] ) ) {
				return;
			}

			$type = 'shipping';

			if ( 'billing' === $this->classic_checkout_default_target() && $this->copy_calculated_address_to_billing( $customer ) ) {
				$type = 'billing';
			}

			$getter = 'get_' . $type . '_city';

			$this->forget_record_unless_it_names_city( (string) $customer->$getter() );
		}

		/**
		 * Whether the store ships to the billing address only (`billing_only`) — the checkout then
		 * has no shipping column and billing IS the delivery destination.
		 *
		 * @since 2.0.6
		 *
		 * @return bool
		 */
		private static function ships_to_billing_only(): bool {
			return function_exists( 'wc_ship_to_billing_address_only' ) && wc_ship_to_billing_address_only();
		}

		/**
		 * The address the CLASSIC checkout ships to before the customer touches the «ship to a
		 * different address» checkbox — `billing` or `shipping` (issue #1368).
		 *
		 * Computed the way WooCommerce computes the checkbox default in
		 * `templates/checkout/form-shipping.php` (the destination option through the
		 * `woocommerce_ship_to_different_address_checked` filter) and resolved through
		 * {@see \Woodev\Framework\Shipping\Pickup\Address_Target::resolve()}: `billing_only` and
		 * `billing` (checkbox unchecked) land on billing, `shipping` (checkbox checked) keeps the
		 * shipping address the calculator already wrote.
		 *
		 * @since 2.0.6
		 *
		 * @return string `billing` or `shipping`.
		 */
		private function classic_checkout_default_target(): string {
			$checked = apply_filters(
				'woocommerce_ship_to_different_address_checked',
				'shipping' === get_option( 'woocommerce_ship_to_destination' ) ? 1 : 0
			);

			return \Woodev\Framework\Shipping\Pickup\Address_Target::resolve( (bool) $checked );
		}

		/**
		 * Writes the country, region, city and postcode the cart calculator saved to the
		 * customer's SHIPPING address onto the BILLING address too (issue #1368). The postcode is
		 * copied even when blank — WooCommerce's own `set_*_location()` does the same, and another
		 * city's postcode must never stay behind a new city. A calculator submitted without a
		 * country has already reset both addresses to the shop base — nothing to copy then.
		 *
		 * @since 2.0.6
		 *
		 * @param object $customer The `WC_Customer` the calculator just saved.
		 *
		 * @return bool Whether billing now carries the calculator's address.
		 */
		private function copy_calculated_address_to_billing( object $customer ): bool {
			if ( ! is_callable( [ $customer, 'get_shipping_country' ] ) || ! is_callable( [ $customer, 'set_billing_city' ] ) || ! is_callable( [ $customer, 'save' ] ) ) {
				return false;
			}

			$country = (string) $customer->get_shipping_country();

			if ( '' === $country ) {
				return false;
			}

			foreach ( [ 'country', 'state', 'postcode', 'city' ] as $part ) {
				$customer->{ 'set_billing_' . $part }( (string) $customer->{ 'get_shipping_' . $part }() );
			}

			$customer->save();

			return true;
		}

		/**
		 * Keeps the stored customer locality consistent with the address the customer just
		 * saved on a My Account address form (issue #332).
		 *
		 * WooCommerce wrote the address TEXT to user meta itself; this decides which RECORD
		 * describes it. The record is the customer's DELIVERY locality (the checkout's shipping
		 * chain, one record per customer shared by both addresses), so the city judged is the
		 * delivery one: the saved shipping city — or the billing city when the store ships to
		 * billing only or no shipping city is saved. Saving EITHER form therefore re-checks it.
		 *
		 * A pick on the form writes nothing until the customer saves (operator decision, s149);
		 * the form carries the picked settlement record in a hidden field and THIS is where it is
		 * written: when it is acceptable ({@see self::persist_picked_record_naming_city()}) it
		 * becomes the customer's explicit record. Otherwise — no pick, a malformed or refused
		 * record, or one that does not name the saved delivery city — the stored record is
		 * dropped when the saved city no longer names it
		 * ({@see self::forget_record_unless_it_names_city()}); a blank delivery city changes
		 * nothing.
		 *
		 * The saved city is read authoritatively: WooCommerce 9.8+ hands the saved
		 * `WC_Customer` as the fourth argument; before that the hook carried only
		 * `( $user_id, $load_address )`, and `WC()->customer` is a copy loaded BEFORE the save,
		 * so the legacy path reads the persisted user fresh through {@see self::saved_customer()}.
		 *
		 * @since 2.0.2
		 *
		 * @internal
		 *
		 * @param int         $user_id      The saved user's id.
		 * @param string      $address_type `'billing'` or `'shipping'` (`$load_address` before WooCommerce 9.8).
		 * @param array       $address      The address fields (WooCommerce 9.8+).
		 * @param object|null $customer     The saved `WC_Customer` (WooCommerce 9.8+).
		 *
		 * @return void
		 */
		public function handle_customer_save_address( int $user_id = 0, string $address_type = '', array $address = [], ?object $customer = null ): void {
			if ( ! in_array( $address_type, [ 'billing', 'shipping' ], true ) || (int) $user_id <= 0 || (int) $user_id !== (int) get_current_user_id() ) {
				return;
			}

			if ( null === $customer ) {
				$customer = $this->saved_customer( (int) $user_id );
			}

			if ( ! is_object( $customer ) || ! is_callable( [ $customer, 'get_billing_city' ] ) || ! is_callable( [ $customer, 'get_shipping_city' ] ) ) {
				return;
			}

			$billing      = (string) $customer->get_billing_city();
			$shipping     = (string) $customer->get_shipping_city();
			$use_billing  = self::ships_to_billing_only() || '' === self::normalize_for_settlement_match( $shipping );
			$city         = $use_billing ? $billing : $shipping;
			$country      = $use_billing ? $this->saved_country( $customer, 'billing' ) : $this->saved_country( $customer, 'shipping' );

			if ( $this->persist_picked_record_naming_city( $city, $country ) ) {
				return;
			}

			$this->forget_record_unless_it_names_city( $city, $country );
		}

		/**
		 * The customer as WooCommerce persisted it, read fresh from the database — the
		 * legacy (pre-9.8) `woocommerce_customer_save_address` signature carries no customer
		 * object, and `WC()->customer` predates the save. A seam, so a unit test needs no
		 * WooCommerce.
		 *
		 * @since 2.0.2
		 *
		 * @param int $user_id The saved user's id.
		 *
		 * @return object|null
		 */
		protected function saved_customer( int $user_id ): ?object {
			if ( ! class_exists( 'WC_Customer' ) ) {
				return null;
			}

			try {
				return new \WC_Customer( $user_id );
			} catch ( \Exception $e ) {
				return null;
			}
		}

		/**
		 * The settlement record the My Account address form carried in its hidden field, as the
		 * raw JSON text — `''` when the field is absent or this request is not WooCommerce's own
		 * nonce-checked address save. A seam, like {@see self::saved_customer()}: it keeps the
		 * superglobal out of the unit tests.
		 *
		 * WooCommerce verifies its `woocommerce-edit_address` nonce before it saves and fires the
		 * hook; it is checked again here because the hook is public and this field is a WRITE
		 * into the customer's location record, the same barrier `POST /location/select` stands
		 * behind (a nonce — no capability check is possible for a customer's own data).
		 *
		 * @since 2.0.2
		 *
		 * @return string
		 */
		protected function posted_picked_record(): string {
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified just below.
			$nonce = isset( $_POST['woocommerce-edit-address-nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['woocommerce-edit-address-nonce'] ) ) : '';

			if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'woocommerce-edit_address' ) ) {
				return '';
			}

			$raw = isset( $_POST[ self::ACCOUNT_RECORD_FIELD ] ) && is_string( $_POST[ self::ACCOUNT_RECORD_FIELD ] ) ? wp_unslash( $_POST[ self::ACCOUNT_RECORD_FIELD ] ) : '';
			// phpcs:enable WordPress.Security.NonceVerification.Missing

			return $raw;
		}

		/**
		 * Persists the settlement record the customer picked on the My Account address form as
		 * their EXPLICIT record (issue #332), when — and only when — all of these hold: the layer
		 * is active, `$city` (the saved delivery city) is not blank, the form carried a record
		 * ({@see self::posted_picked_record()}), it parses through
		 * {@see \Woodev\Framework\Shipping\Location\Location_Record::from_array()} (the same
		 * contract `POST /location/select` enforces) at the settlement level, the service accepts
		 * it ({@see \Woodev\Framework\Shipping\Location\Location_Service::accepts_posted_pick()}),
		 * and it NAMES `$city` — a tampered or stale field can never attach a record to a city
		 * the customer did not save.
		 *
		 * @since 2.0.2
		 *
		 * @param string $city The saved delivery city text.
		 *
		 * @return bool Whether the record was written; `false` leaves the caller to the forget path.
		 */
		private function persist_picked_record_naming_city( string $city, string $country = '' ): bool {
			if ( '' === self::normalize_for_settlement_match( $city ) ) {
				return false;
			}

			$service = $this->location_service();

			if ( ! $service->is_active() ) {
				return false;
			}

			$raw = trim( $this->posted_picked_record() );

			if ( '' === $raw ) {
				return false;
			}

			$data = json_decode( $raw, true );

			if ( ! is_array( $data ) ) {
				return false;
			}

			try {
				$record = \Woodev\Framework\Shipping\Location\Location_Record::from_array( $data );
			} catch ( \InvalidArgumentException $exception ) {
				return false;
			}

			if ( \Woodev\Framework\Shipping\Location\Location_Record::LEVEL_SETTLEMENT !== $record->level()
				|| ! $this->city_names_record( $city, $record, $country )
				|| ! $service->accepts_posted_pick( $record ) ) {
				return false;
			}

			return $service->set_customer_record( $record, false );
		}

		/**
		 * Forgets the customer's stored settlement record when `$city` — the text WooCommerce
		 * saved — no longer names it (shared by the cart calculator, #331, and the My Account
		 * address forms, #332). A given `$country` (the saved country of the same address) must
		 * also match the record's — a record from another country is forgotten. A blank city,
		 * an inactive layer or a customer without a settlement-level record change nothing.
		 *
		 * @since 2.0.2
		 *
		 * @param string $city    The saved city text.
		 * @param string $country The saved country code of that address, or `''` to judge the city alone.
		 *
		 * @return void
		 */
		private function forget_record_unless_it_names_city( string $city, string $country = '' ): void {
			if ( '' === self::normalize_for_settlement_match( $city ) ) {
				return;
			}

			$service = $this->location_service();

			if ( ! $service->is_active() ) {
				return;
			}

			$record = $service->get_customer_record_at( 'settlement' );

			if ( null !== $record && ! $this->city_names_record( $city, $record, $country ) ) {
				$service->forget_customer_record();
			}
		}

		/**
		 * Whether `$city` (a saved free-text city) names the settlement of `$record`, compared
		 * the way WooCommerce's text and the record's bare name can meet
		 * ({@see self::normalize_city_for_comparison()}). When `$country` — the saved country of
		 * the SAME address the city is judged from — is given, the record must also belong to it:
		 * the same city text in another country is a different place. A blank `$country` judges
		 * the city alone.
		 *
		 * A nested record («рп Черкизово» inside «г Пушкино») is named by both «Черкизово» and a
		 * saved «Пушкино» ({@see \Woodev\Framework\Shipping\Location\Location_Record::names_locality()}).
		 *
		 * @since 2.0.2
		 * @since 2.0.26 Accepts a nested settlement's own name and its parent's.
		 *
		 * @param string                                              $city    The saved city text.
		 * @param \Woodev\Framework\Shipping\Location\Location_Record $record  The stored record.
		 * @param string                                              $country The saved country code of that address, or `''`.
		 *
		 * @return bool
		 */
		private function city_names_record( string $city, \Woodev\Framework\Shipping\Location\Location_Record $record, string $country = '' ): bool {
			if ( '' !== $country && strtoupper( $country ) !== strtoupper( $record->country() ) ) {
				return false;
			}

			if ( '' !== $record->own_locality_name() ) {
				return $record->names_locality( $city );
			}

			// A record with no locality name is shown — and compared — by its label.
			return self::normalize_city_for_comparison( $city ) === self::normalize_city_for_comparison( $record->label() );
		}

		/**
		 * The country code WooCommerce saved on one address of `$customer`, `''` when the
		 * customer cannot say (see {@see self::city_names_record()}).
		 *
		 * @since 2.0.2
		 *
		 * @param object $customer The saved `WC_Customer`.
		 * @param string $type     `'billing'` or `'shipping'`.
		 *
		 * @return string
		 */
		private function saved_country( object $customer, string $type ): string {
			$getter = 'get_' . $type . '_country';

			return is_callable( [ $customer, $getter ] ) ? (string) $customer->$getter() : '';
		}

		/**
		 * Normalizes a city name for the calculator-versus-record comparison: lower-cased,
		 * «ё» folded to «е», whitespace collapsed, and a leading settlement-type word dropped
		 * («г. Москва», «город Москва», «пос Внуково»). The record's own `type` is stripped
		 * first (it is what the provider actually emits), then the common Russian types, so
		 * WooCommerce's free-text city and the record's bare name meet on the same string. A
		 * prefix is only dropped when a name remains behind it.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 The steps live in {@see \Woodev\Framework\Shipping\Location\Location_Record::normalize_city_name()},
		 *              shared unchanged with the Store API rule and the Checkout Blocks chooser
		 *              (SP-11 C-1, #1087).
		 *
		 * @param string $value The city text.
		 * @param string $type  The record's own settlement type, or ''.
		 *
		 * @return string
		 */
		private static function normalize_city_for_comparison( string $value, string $type = '' ): string {
			return \Woodev\Framework\Shipping\Location\Location_Record::normalize_city_name( $value, $type );
		}

		/**
		 * Enqueues one script handle, but only when its file actually exists on disk.
		 *
		 * The Location Provider layer's client scripts (Tasks 10-11) land in a later
		 * PR block; calling this NOW, before those files exist, is a deliberate no-op
		 * rather than a dead registration — mirrors
		 * {@see \Woodev\Framework\Shipping\Pickup\Pickup_Handler::enqueue_script_if_built()}'s
		 * own "never register a dependency on a handle nothing enqueued" discipline
		 * (gotcha `built-on-both-sides-with-no-caller-in-the-middle`): an unconditional
		 * `wp_enqueue_script()` pointed at a file that does not exist would 404 in the
		 * browser the moment this layer goes active; a guarded one simply enqueues
		 * nothing until the file is there.
		 *
		 * @since 2.0.2
		 *
		 * @param string   $handle   the script handle to register.
		 * @param string   $relative path relative to the assets directory.
		 * @param string[] $deps     script dependencies.
		 *
		 * @return bool true when the script was enqueued; false when its file is missing.
		 */
		private function enqueue_script_if_built( string $handle, string $relative, array $deps ): bool {
			$path = self::asset_path( $relative );

			if ( ! static::asset_exists( $path ) ) {
				return false;
			}

			wp_enqueue_script( $handle, self::asset_url( $relative ), $deps, self::asset_version( $path ), true );

			return true;
		}

		/**
		 * Enqueues one stylesheet handle, but only when its file actually exists on disk.
		 *
		 * The CSS counterpart of {@see self::enqueue_script_if_built()} — same "never register a
		 * `href` that would 404" discipline, same {@see self::asset_exists()} seam, applied to
		 * `location.css` (the typeahead's own suggestion-listbox styles). Mirrors
		 * {@see \Woodev\Framework\Shipping\Pickup\Pickup_Handler::enqueue_style_if_built()}.
		 *
		 * @since 2.0.2
		 *
		 * @param string   $handle   the style handle to register.
		 * @param string   $relative path relative to the assets directory.
		 * @param string[] $deps     style dependencies.
		 *
		 * @return bool true when the style was enqueued; false when its file is missing.
		 */
		private function enqueue_style_if_built( string $handle, string $relative, array $deps ): bool {
			$path = self::asset_path( $relative );

			if ( ! static::asset_exists( $path ) ) {
				return false;
			}

			wp_enqueue_style( $handle, self::asset_url( $relative ), $deps, self::asset_version( $path ) );

			return true;
		}

		/**
		 * Whether an asset file exists on disk. A protected static seam so a test
		 * probe can simulate "already built" without touching the real filesystem —
		 * mirrors {@see \Woodev\Framework\Shipping\Pickup\Pickup_Handler::asset_exists()}.
		 *
		 * @since 2.0.2
		 *
		 * @param string $path absolute filesystem path.
		 *
		 * @return bool
		 */
		protected static function asset_exists( string $path ): bool {
			return file_exists( $path );
		}

		/**
		 * Resolves an asset's cache-busting version string: the file's own mtime, or
		 * {@see \Woodev_Plugin::VERSION} as a defensive fallback for a file removed
		 * between {@see self::asset_exists()}'s check and this call (every real call
		 * site checks existence first via {@see self::enqueue_script_if_built()}).
		 *
		 * @since 2.0.2
		 *
		 * @param string $path absolute filesystem path.
		 *
		 * @return string
		 */
		private static function asset_version( string $path ): string {
			return file_exists( $path ) ? (string) filemtime( $path ) : (string) \Woodev_Plugin::VERSION;
		}

		/**
		 * Registers the field-source REST route for this handler.
		 *
		 * Delegates to {@see Field_Source_Controller::register_routes()} so the route
		 * is available on all REST requests, not just checkout-page loads.
		 *
		 * @since 2.0.2
		 *
		 * @return void
		 */
		public function register_rest(): void {
			( new \Woodev\Framework\Shipping\Rest_Api\Field_Source_Controller( $this->fields, $this->plugin_id() ) )->register_routes();
		}

		/**
		 * Warns when two handlers try to enhance the same native WC field in incompatible ways.
		 *
		 * Maintains a static registry of native-field-id → plugin_id → claim signature
		 * (see {@see self::native_claim_signature()}). If a field id that belongs to the
		 * WooCommerce billing/shipping address namespace (see {@see is_native_wc_field()})
		 * is already claimed by a different handler with a DIFFERENT signature — or by a
		 * second DIRECT declaration — fires `_doing_it_wrong` so the developer sees the
		 * conflict immediately. Advisory only: the last registration wins.
		 *
		 * Carrier plugins that ask the store-level location layer for the SAME level on one
		 * id ({@see Field::source_location()}) are NOT reported, whatever else each of them
		 * declares: A (region + settlement + address) next to B (region + settlement) is the
		 * supported multi-carrier case (#1179). The classic checkout folds every declaration
		 * sharing a native id into ONE cascade (`location-cascade.js`, SHARED CASCADE —
		 * issue #1187), and the block checkout renders one fleet-wide chooser
		 * ({@see self::locality_blocks_config()}), so a city pick reaches every declaration.
		 * Reported: two direct declarations, a direct declaration against a location field,
		 * and two different levels on one id.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Plugins declaring the identical set of location levels no longer conflict.
		 * @since 2.0.2 Plugins declaring the same level on an id no longer conflict even when
		 *              their level sets differ — the classic cascade is shared (issue #1187).
		 *
		 * @return void
		 */
		protected function guard_native_field_conflicts(): void {

			$plugin_id = $this->plugin_id();
			$fields    = array_filter(
				$this->effective_fields(),
				fn( $field, $id ): bool => $this->is_native_wc_field( (string) $id ),
				ARRAY_FILTER_USE_BOTH
			);

			foreach ( $fields as $id => $field ) {
				$signature = self::native_claim_signature( $field );

				foreach ( self::$native_field_registry[ $id ] ?? [] as $other_plugin => $other_signature ) {
					if ( $other_plugin === $plugin_id ) {
						continue;
					}

					if ( 'direct' === $signature || $other_signature !== $signature ) {
						_doing_it_wrong(
							__METHOD__,
							sprintf(
								"checkout field '%s' is enhanced by more than one shipping plugin; last registration wins",
								$id
							),
							'2.0.2'
						);

						break;
					}
				}

				self::$native_field_registry[ $id ][ $plugin_id ] = $signature;
			}
		}

		/**
		 * The claim a field descriptor makes on its native WooCommerce id, for the conflict guard.
		 *
		 * `location:<level>` for a Location-Provider field (its fan-out variants included): two
		 * plugins compare equal when they ask the store-level location layer for the same level
		 * on that id. `direct` for everything else, which never compares equal to another
		 * plugin's claim.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 No longer carries the declaring plugin's whole level set: the classic
		 *              cascade is shared across plugins (issue #1187), so the set no longer
		 *              decides whether a shared id works.
		 *
		 * @param array<string, mixed> $field a descriptor from {@see self::effective_fields()}.
		 *
		 * @return string
		 */
		private static function native_claim_signature( array $field ): string {
			if ( 'location' === ( $field['source_kind'] ?? null ) ) {
				return 'location:' . (string) ( $field['location_level'] ?? '' );
			}

			return 'direct';
		}

		/**
		 * Resets the static native-field registry, the pickup-declaration
		 * reconciliation gate, and the registered-instances list.
		 *
		 * Provided for unit-test teardown so that tests that register handlers with
		 * conflicting native-field ids, or that exercise {@see reconcile_pickup_declarations()}
		 * or {@see self::apply_gateway_coordination()}, do not bleed state into subsequent
		 * tests.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Also resets {@see self::$pickup_declarations_reconciled} (#736).
		 * @since 2.0.2 Also resets {@see self::$instances} (#713).
		 *
		 * @return void
		 */
		public static function reset_native_field_registry(): void {
			self::$native_field_registry          = [];
			self::$pickup_declarations_reconciled = [];
			self::$instances                      = [];
		}

		/**
		 * Resolves the filesystem path to a shipping-framework asset.
		 *
		 * Mirrors {@see asset_url()} but returns a local path suitable for
		 * `filemtime()` and `file_exists()` checks.
		 *
		 * Callers pass the SOURCE name (`js/frontend/phone-mask.js`); the `.min` sibling is what is
		 * resolved unless `SCRIPT_DEBUG` is on ({@see \Woodev_Plugin::get_assets_suffix()}). A name that
		 * is already minified (the vendored `js/vendor/imask.min.js`) is returned as given.
		 *
		 * @since 2.0.2
		 *
		 * @param string $relative path relative to the assets directory
		 *
		 * @return string absolute filesystem path to the asset
		 */
		private static function asset_path( string $relative ): string {
			$relative = ltrim( $relative, '/' );

			if ( 1 !== preg_match( '/\.min\.(js|css)$/', $relative ) ) {
				$relative = (string) preg_replace( '/\.(js|css)$/', \Woodev_Plugin::get_assets_suffix() . '.$1', $relative );
			}

			return dirname( __DIR__ ) . '/assets/' . $relative;
		}

		/**
		 * Resolves a URL within the shipping-framework assets directory.
		 *
		 * This file lives in `checkout/`, a direct child of the shipping-method root;
		 * `assets/` is ALSO a direct child of that root — a sibling of `checkout/`, not of
		 * this file's own directory. Resolving from this file keeps the handler
		 * self-contained — it needs no plugin instance to locate its assets.
		 *
		 * @since 2.0.2
		 *
		 * @param string $relative path relative to the assets directory
		 *
		 * @return string absolute URL to the asset
		 */
		private static function asset_url( string $relative ): string {
			$file = self::asset_path( $relative );

			return plugins_url( basename( $file ), $file );
		}

		/**
		 * Injects the managed fields into the WooCommerce checkout fields.
		 *
		 * @internal
		 *
		 * @since 1.5.0
		 *
		 * @param mixed $checkout_fields the WC checkout fields, keyed by section
		 *
		 * @return array<string, mixed>
		 */
		public function handle_checkout_fields( $checkout_fields ): array {
			return $this->inject( (array) $checkout_fields );
		}

		/**
		 * Validates the posted field values during the checkout validation phase.
		 *
		 * Runs while WooCommerce is still collecting validation errors, so a blank
		 * required field or a failing `validate_callback` halts checkout before an order
		 * exists.
		 *
		 * @internal
		 *
		 * @since 1.5.0
		 * @since 2.0.2 Builds a `$state` map (chosen shipping method + billing country) and
		 *              passes it to `validate()` so conditional-required specs (A2) can be
		 *              resolved at validation time.
		 * @since 2.0.2 Also runs {@see self::guard_custom_settlement()} — the server-side
		 *              backstop for the #528 custom-settlement opt-in (issue #531), fed the
		 *              country of the active section ({@see self::posted_country_for_section()}).
		 * @since 2.1.38 Hooked on `woocommerce_after_checkout_validation` instead of
		 *              `woocommerce_checkout_process`, and validates against the method the order
		 *              is placed with ({@see self::placed_method_id()}, #1825).
		 *
		 * @return void
		 */
		public function handle_checkout_process(): void {
			$country = $this->posted_country();
			$state   = [
				'chosen_shipping_method' => self::placed_method_id(),
				'country'                => $country,
			];
			$values = $this->sanitize_posted_data( $this->get_posted_data() );

			$this->validate( $values, $state );

			// The guard is scoped to the section whose field it guards — the client chooser
			// reads `#shipping_country` for a shipping-section node, never billing's value.
			$section = \Woodev\Framework\Shipping\Pickup\Address_Target::resolve( $this->posted_ship_to_different_address() );

			$this->guard_custom_settlement( $values, $this->posted_country_for_section( $section ), $section );
		}

		/**
		 * Server-side backstop for the #528 custom-settlement opt-in (issue #531).
		 *
		 * #528 shipped the merchant opt-in "Разрешить использовать города не из
		 * списка" CLIENT-SIDE only: OFF, `location-cascade.js` locks the customer to a
		 * settlement actually picked from the `ajax-select2` widget; ON, the widget
		 * gets `tags: true` and a hand-typed settlement is let through. A cached
		 * checkout page, a stale JS bundle, or a hand-edited form never runs that
		 * client-side code at all, so the option was unenforced the moment any of
		 * those happened — this method is the enforcement.
		 *
		 * THE DISCRIMINATOR IS THE SERVER RECORD, never a client-supplied flag
		 * (operator decision, 26.08.2026): a flag would not survive exactly the three
		 * holes this guard exists for — none of them POSTs it. A real pick goes
		 * through `POST /location/select` and leaves a customer record at
		 * {@see \Woodev\Framework\Shipping\Location\Location_Record::LEVEL_SETTLEMENT}
		 * ({@see \Woodev\Framework\Shipping\Location\Location_Service::get_customer_record_at()});
		 * a select2 TAG pick does not (#528: "a tag pick is NOT a record pick — no
		 * `/select`, no record"). So: option OFF AND the posted settlement does not
		 * match that record -> reject the checkout.
		 *
		 * Known, accepted cost: the record lives in the WooCommerce session and is
		 * emptied by a provider switch or a lost session, in which case an honest
		 * customer is refused. Mitigated because in exactly those cases the chain
		 * empties and the address field locks anyway (s78) — the customer must re-pick
		 * regardless — and the refusal self-heals the instant a new pick writes a new
		 * record. Deliberately no extra machinery added to "fix" this.
		 *
		 * SCOPE: `ajax-select2` only. `woocommerce_after_checkout_validation` sees every posted
		 * settlement regardless of field mode, but `typeahead` is a plain `<input>`
		 * that has NEVER been validated against the provider — a check not bound to
		 * the mode would silently start blocking free text on already-installed
		 * sites, in a mode where the #528 opt-in is not even offered.
		 *
		 * Only checks the settlement field on the column that CURRENTLY determines
		 * delivery ({@see self::settlement_field_id_for_section()}; AGENT-RULES.md
		 * Rule 7c) — when both columns carry the field (Rule 7b), the OTHER one has no
		 * live cascade attached and was never stamped by `fieldValueFor()` in
		 * `location-cascade.js`, so comparing it would not be testing what #531 is
		 * about.
		 *
		 * STANDS DOWN when the chooser cannot operate for the posted country
		 * ({@see \Woodev\Framework\Shipping\Location\Location_Service::is_level_chooser_available()}:
		 * layer inactive, e.g. no provider token, or the provider does not serve the
		 * settlement level there). The stored `ajax-select2` mode outlives both, but
		 * the buyer then has plain inputs and no way to pick a record, so demanding
		 * one would block the whole checkout — whichever carrier was chosen.
		 *
		 * A blank posted value is not this method's concern — that is required-field
		 * territory, already {@see self::validate()}'s job (mirrors
		 * {@see \Woodev\Framework\Shipping\Pickup\Pickup_Handler::handle_checkout_process()}'s
		 * own docblock for the same reasoning).
		 *
		 * @since 2.0.2
		 *
		 * @param array<string, mixed> $values         clean values keyed by field id, as
		 *     returned by {@see self::sanitize_posted_data()}
		 * @param string               $country        the posted country of `$active_section`
		 *     ({@see self::posted_country_for_section()}) — the country the client chooser for
		 *     that section's field is scoped to, so availability and the record lookup agree
		 *     with what the buyer actually sees
		 * @param string               $active_section `billing` or `shipping` — the column
		 *     {@see \Woodev\Framework\Shipping\Pickup\Address_Target::resolve()} currently
		 *     resolves to
		 *
		 * @return bool true when nothing blocks checkout; false when a notice was added
		 */
		public function guard_custom_settlement( array $values, string $country, string $active_section ): bool {
			// Nothing to ship, nothing to settle: the settlement field is not this checkout's business (#1664).
			if ( ! Checkout_Config::cart_needs_shipping() ) {
				return true;
			}

			$service = $this->location_service();

			if ( $service->is_custom_settlement_allowed() ) {
				return true;
			}

			if ( \Woodev\Framework\Shipping\Location\Location_Provider_Registry::MODE_AJAX_SELECT2 !== $service->get_field_mode_settlement() ) {
				return true;
			}

			// The stored mode survives a removed provider token or a country the provider
			// does not cover, but then the buyer has plain inputs and no way to pick a
			// record — demanding one would block every checkout, whatever the carrier.
			if ( ! $service->is_level_chooser_available( \Woodev\Framework\Shipping\Location\Location_Record::LEVEL_SETTLEMENT, $country ) ) {
				return true;
			}

			$field_id = $this->settlement_field_id_for_section( $active_section );

			if ( null === $field_id ) {
				return true;
			}

			$posted = (string) ( $values[ $field_id ] ?? '' );

			if ( self::is_blank( $posted ) ) {
				return true;
			}

			$record   = $service->get_customer_record_at(
				\Woodev\Framework\Shipping\Location\Location_Record::LEVEL_SETTLEMENT,
				$country
			);
			$expected = self::settlement_record_value( $record );

			// The record's own name is what the City field posts; a nested record («рп
			// Черкизово» in «г Пушкино») also accepts its parent, which a client that predates
			// city mode still posts (city mode spec §4.4).
			if (
				null !== $record
				&& '' !== $expected
				&& ( self::normalize_for_settlement_match( $posted ) === self::normalize_for_settlement_match( $expected ) || $record->names_locality( $posted ) )
			) {
				return true;
			}

			$this->add_error( self::custom_settlement_error_message() );

			return false;
		}

		/**
		 * Returns whether the customer ticked "ship to a different address".
		 *
		 * Mirrors {@see self::posted_country()}: WooCommerce verifies the checkout
		 * nonce before its checkout hooks fire, so no separate nonce check is
		 * performed here. Feeds
		 * {@see \Woodev\Framework\Shipping\Pickup\Address_Target::resolve()} from
		 * {@see self::handle_checkout_process()} — see that class's own docblock for
		 * why the redundant `wc_ship_to_billing_address_only()` guard inside
		 * `resolve()` is harmless when fed the raw posted flag.
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		private function posted_ship_to_different_address(): bool {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce before its checkout hooks fire; values are cleaned in sanitize_posted_data().
			return ! empty( $_POST['ship_to_different_address'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated
		}

		/**
		 * The effective field id carrying the SETTLEMENT level on `$section`, or
		 * `null` when no such field exists there.
		 *
		 * A field is not guaranteed to exist on the requested section at all — Rule 7b
		 * attaches a Location-Provider field to `billing` alone under "force shipping
		 * to billing", and the id-precedence rule documented on
		 * {@see self::effective_fields()} can let a direct declaration steal the
		 * fan-out variant's slot, leaving the live cascade on the OTHER column
		 * entirely (that method's own "KNOWN CONSEQUENCE" note). Both are legitimate
		 * configurations this guard simply has nothing to check in — it returns
		 * `null` and {@see self::guard_custom_settlement()} stands down.
		 *
		 * @since 2.0.2
		 *
		 * @param string $section `billing` or `shipping`
		 *
		 * @return string|null
		 */
		private function settlement_field_id_for_section( string $section ): ?string {
			foreach ( $this->effective_fields() as $id => $field ) {
				if (
					\Woodev\Framework\Shipping\Location\Location_Record::LEVEL_SETTLEMENT === ( $field['location_level'] ?? null )
					&& $section === ( $field['section'] ?? null )
				) {
					return $id;
				}
			}

			return null;
		}

		/**
		 * The text a SETTLEMENT-level location field carries for `$record` — the PHP
		 * mirror of the settlement branch of `fieldValueFor()` in
		 * `location-cascade.js`: the component's bare `name`, WITHOUT its `type` (the
		 * operator's carriers reject a locality name with its prefix, e.g. "г
		 * Жуковский" where "Жуковский" resolves — s70 rig pass), falling back to the
		 * record's `label` only when the derivation yields nothing at all. No PHP-side
		 * derivation of this existed before #531 (checked: {@see \Woodev\Framework\Shipping\Rest_Api\Location_Controller}
		 * inlines the same `settlement()['name']` read at its own two call sites
		 * rather than sharing a helper).
		 *
		 * A nested record («рп Черкизово» inside «г Пушкино») carries its OWN locality's name
		 * ({@see \Woodev\Framework\Shipping\Location\Location_Record::own_locality_name()}), the
		 * value city mode posts — not its parent's (city mode spec §4.4).
		 *
		 * @since 2.0.2
		 * @since 2.0.26 A nested settlement's own name, not its parent city's.
		 *
		 * @param \Woodev\Framework\Shipping\Location\Location_Record|null $record
		 *
		 * @return string
		 */
		private static function settlement_record_value( ?\Woodev\Framework\Shipping\Location\Location_Record $record ): string {
			if ( null === $record ) {
				return '';
			}

			$name = $record->own_locality_name();

			return '' !== $name ? $name : $record->label();
		}

		/**
		 * Normalizes a settlement value for the #531 posted-vs-record comparison:
		 * trimmed, `mb_strtolower`-ed — tolerant of what a form round-trip legitimately
		 * changes (surrounding whitespace, case), intolerant of everything else. Same
		 * discipline as
		 * {@see \Woodev\Framework\Shipping\Rest_Api\Location_Controller::normalize_for_stale_pick_comparison()}
		 * ("never a near/fuzzy match"). Gotcha `a-locality-display-name-is-not-an-identifier`
		 * does not apply here: both sides are derived from the SAME customer record
		 * within the SAME request, never compared across locales or accounts — the
		 * hazard that gotcha warns about is a stored, cross-request/cross-locale
		 * identity comparison, which this is not.
		 *
		 * @since 2.0.2
		 *
		 * @param string $value
		 *
		 * @return string
		 */
		private static function normalize_for_settlement_match( string $value ): string {
			return mb_strtolower( trim( $value ) );
		}

		/**
		 * The #531 error notice — pulled from the SAME filtered `woodev_location_i18n`
		 * strings the location typeahead's client-side config already reads
		 * ({@see \Woodev\Framework\Shipping\Checkout\Checkout_Config::location_i18n_strings()}),
		 * so a plugin overriding that filter changes this message too and the default
		 * text is never duplicated between the two call sites.
		 *
		 * @since 2.0.2
		 *
		 * @return string
		 */
		private static function custom_settlement_error_message(): string {
			return (string) ( Checkout_Config::location_i18n_strings()['invalidSettlement'] ?? '' );
		}

		/**
		 * Sanitizes, validates and saves the posted values onto the created order.
		 *
		 * Fires on `woocommerce_checkout_order_processed`, AFTER the order has been saved,
		 * so it has a real id and meta persistence works on classic + HPOS storage. Only
		 * reached once validation has passed, so the re-validation inside
		 * {@see self::process()} adds no duplicate notices.
		 *
		 * @internal
		 *
		 * @since 1.5.0
		 *
		 * @param int                  $order_id    the created order id (unused; the order object is used)
		 * @param array<string, mixed> $posted_data the posted checkout data (unused; raw post is read directly)
		 * @param \WC_Order            $order       the created, saved order
		 *
		 * @return void
		 */
		public function handle_checkout_order_processed( int $order_id, array $posted_data, \WC_Order $order ): void {
			$this->process( $this->get_posted_data(), $order );
		}

		/**
		 * Persists the framework's order data for a BLOCK checkout (Store API) order.
		 *
		 * The block checkout fires none of the classic `woocommerce_checkout_*` hooks this
		 * handler listens to (measured on the rig, #962 I0 §3), so before this a carrier
		 * order placed there ended with no framework meta at all. `…_order_processed` is
		 * its analogue of `woocommerce_checkout_order_processed`, but carries no
		 * `$posted_data`: the same input is DERIVED from what does exist —
		 *
		 *  - the chosen method comes from the order's first shipping line;
		 *  - the address-shaped managed fields come from the order's own address getters;
		 *  - anything else (the pickup point chosen through the REST `select` route lives in
		 *    the session, not in a hidden input) is contributed through the
		 *    `woodev_shipping_store_api_posted_data` filter — see
		 *    {@see self::store_api_posted_data()}.
		 *
		 * From there it is the classic tail: {@see self::commit_values()} — same stale-pickup
		 * drop, same writes, same `checkout_field_saved` / `checkout_data_saved` /
		 * `checkout_processed` hooks, so a plugin listening to them sees a block-checkout
		 * order exactly like a classic one. Form validation is deliberately NOT run: the
		 * block form cannot supply a custom field, and by this point the order exists.
		 *
		 * @internal
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order $order the created order
		 *
		 * @return void
		 */
		public function handle_store_api_order_processed( \WC_Order $order ): void {
			$this->commit_values(
				$order,
				$this->sanitize_posted_data( $this->store_api_posted_data( $order ) ),
				self::store_api_chosen_method( $order )
			);
		}

		/**
		 * Refuses blank pickup slots, deferring registered fields to the Store API adapter.
		 *
		 * @since 2.0.2
		 * @param \WC_Order $order Order about to be paid.
		 * @param \WP_Error $errors Shared payment validation errors.
		 * @return void
		 */
		public function handle_store_api_validate_order( \WC_Order $order, \WP_Error $errors ): void {
			// WooCommerce reuses the draft's pending/failed order on payment retry. Recheck its
			// billing locality there too; unrelated and completed orders must not alter the record.
			if ( 'billing_only' === get_option( 'woocommerce_ship_to_destination', 'shipping' ) && $order->has_status( [ 'checkout-draft', 'pending', 'failed' ] ) ) {
				$address = $this->store_api_delivery_address( $order );
				$this->forget_record_unless_it_names_city( $address['city'], $address['country'] );
			}

			foreach ( $this->pickup_point_errors( $order, true ) as $message ) {
				// Every carrier plugin registers its own handler; do not repeat one sentence.
				if ( ! in_array( $message, $errors->get_error_messages(), true ) ) {
					$errors->add( 'woodev_shipping_pickup_point_required', $message );
				}
			}
		}

		/**
		 * The billing address used for locality validation in billing-only mode. WooCommerce submits
		 * billing as shipping there, but the order's billing fields remain the authoritative source.
		 *
		 * @since 2.0.2
		 *
		 * @param object $order The Store API checkout order.
		 *
		 * @return array{city: string, state: string, country: string}
		 */
		protected function store_api_delivery_address( object $order ): array {
			return [
				'city'    => (string) call_user_func( [ $order, 'get_billing_city' ] ),
				'state'   => (string) call_user_func( [ $order, 'get_billing_state' ] ),
				'country' => (string) call_user_func( [ $order, 'get_billing_country' ] ),
			];
		}

		/**
		 * The WooCommerce 7.0–9.8 counterpart of {@see self::handle_store_api_validate_order()}
		 * — refuses a block checkout pickup order that has no pickup point, on a WooCommerce
		 * whose Store API has no `woocommerce_checkout_validate_order_before_payment` (issue
		 * #966).
		 *
		 * Hooked to `woocommerce_store_api_checkout_update_order_from_request`, which every
		 * supported version fires from `POST /checkout` with the draft order already built
		 * (shipping line included) and before payment — introduced with the Store API's
		 * checkout route (WooCommerce Blocks 6.3, i.e. long before WooCommerce 7.0). Throwing a
		 * `RouteException` from it is how the route itself refuses an order (a `400`).
		 *
		 * The hook is NOT a validation hook, and two guards keep it from acting like one where
		 * it must not:
		 *
		 * - WooCommerce 9.8.0 added the draft `PUT`/`PATCH /checkout` route (the block saves the
		 *   form there while the customer is still filling it), which fires this same hook —
		 *   refusing there would break the block before a point could be chosen. Only the
		 *   request's method tells the two apart, so only `POST` is checked.
		 * - When the validate-before-payment hook exists, that hook does the job (later, with
		 *   the other validation errors gathered into one message) and this stays silent.
		 *
		 * @internal
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order        $order   the draft order being built
		 * @param \WP_REST_Request $request the Store API request
		 *
		 * @return void
		 *
		 * @throws \Exception the Store API's `RouteException` (a `400`) when the pickup point is missing.
		 */
		public function handle_store_api_update_order_from_request( \WC_Order $order, \WP_REST_Request $request ): void {
			if ( 'POST' !== strtoupper( (string) $request->get_method() ) || $this->store_api_has_validate_hook() ) {
				return;
			}

			$messages  = $this->pickup_point_errors( $order );
			$exception = '\\Automattic\\WooCommerce\\StoreApi\\Exceptions\\RouteException';

			if ( [] === $messages || ! class_exists( $exception ) ) {
				return;
			}

			throw new $exception( 'woodev_shipping_pickup_point_required', esc_html( implode( ' ', $messages ) ), 400 );
		}

		/**
		 * Whether this WooCommerce's Store API has `woocommerce_checkout_validate_order_before_payment`
		 * (9.9.0+) — detected on the class that actually runs (core's, or the Blocks plugin's
		 * when that one is newer) rather than on a version number.
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		protected function store_api_has_validate_hook(): bool {
			$controller = '\\Automattic\\WooCommerce\\StoreApi\\Utilities\\OrderController';

			return class_exists( $controller ) && method_exists( $controller, 'perform_custom_order_validation' );
		}

		/**
		 * The messages that refuse a block checkout order: one per blank pickup slot when the
		 * order's shipping method is a pickup method, none otherwise.
		 *
		 * The chosen method comes from the order's shipping line and the point from the
		 * `woodev_shipping_store_api_posted_data` filter (the session's selection map) — the
		 * same two inputs {@see self::handle_store_api_order_processed()} persists from, so
		 * "refused here" and "would have been saved there" cannot disagree. Wording is the
		 * classic per-field message ({@see self::required_message()}) for unregistered slots.
		 * Registered pickup fields defer to the adapter so one carrier emits one refusal.
		 *
		 * This hook also fires for pay-for-order against existing/admin-created orders,
		 * where no picker is available. Only checkout drafts belong to this backstop;
		 * the Store API pickup adapter validates retries of the session draft separately.
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order $order the order being placed
		 * @param bool      $defer_registered Whether to defer registered fields to the pickup adapter.
		 *
		 * @return string[]
		 */
		private function pickup_point_errors( \WC_Order $order, bool $defer_registered = false ): array {
			if ( ! $order->has_status( 'checkout-draft' ) ) {
				return [];
			}
			$requires_pickup_methods = $this->requires_pickup_methods ?? Checkout_Config::pickup_method_ids();

			if ( [] === $requires_pickup_methods || ! self::chosen_method_matches( self::store_api_chosen_method( $order ), $requires_pickup_methods ) ) {
				return [];
			}

			$values   = $this->sanitize_posted_data( array_merge( $this->read_values( $order ), $this->store_api_posted_data( $order ) ) );
			$messages = [];

			foreach ( $this->pickup_slot_fields() as $pickup_field ) {
				if ( $defer_registered && \Woodev\Framework\Shipping\Pickup\Store_Api_Pickup::validates_field( $order, $this->plugin_id(), $pickup_field['id'] ) ) {
					continue;
				}
				if ( self::is_blank( $values[ $pickup_field['id'] ] ?? '' ) ) {
					$messages[] = self::required_message( $pickup_field );
				}
			}

			return array_values( array_unique( $messages ) );
		}

		/**
		 * Builds the classic-shaped "posted" array for a Store API order — what
		 * {@see self::sanitize_posted_data()} expects, derived from the order.
		 *
		 * Native address fields (`billing_*` / `shipping_*`, which reach the
		 * `checkout_data_saved` payload but are never written as plugin meta) are read from
		 * the order's getters where one exists. The result then passes through the
		 * `woodev_shipping_store_api_posted_data` filter: the Store API's counterpart to the
		 * `woocommerce_checkout_posted_data` filter the classic checkout offers, and where a
		 * value that lives outside the order (the remembered pickup point) is contributed.
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order $order the created order
		 *
		 * @return array<string, mixed> raw values keyed by field id
		 */
		protected function store_api_posted_data( \WC_Order $order ): array {
			$posted = [];

			foreach ( $this->effective_fields() as $id => $field ) {
				if ( ! $this->is_native_wc_field( $id ) ) {
					continue;
				}

				$getter = [ $order, 'get_' . $id ];

				if ( is_callable( $getter ) ) {
					$posted[ $id ] = call_user_func( $getter );
				}
			}

			/**
			 * Filters the values a Store API (block checkout) order carries for the framework's
			 * checkout fields.
			 *
			 * The block checkout posts no form, so the classic `$_POST` the fields are normally
			 * read from does not exist. Each contributor adds only the field id it owns, keyed
			 * exactly like the classic form field — e.g. the pickup handler adds the point id
			 * remembered in the session under its own field id.
			 *
			 * @since 2.0.2
			 *
			 * @param array<string, mixed> $posted raw values keyed by field id
			 * @param \WC_Order            $order  the created order
			 */
			$filtered = apply_filters( 'woodev_shipping_store_api_posted_data', $posted, $order );

			return is_array( $filtered ) ? $filtered : $posted;
		}

		/**
		 * The bare id of the shipping method a Store API order was placed with — its first
		 * shipping line, the same "package 0" the classic path reads from `shipping_method[0]`.
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order $order the created order
		 *
		 * @return string bare method id (no `:instance_id`), or empty string when the order has no shipping line
		 */
		private static function store_api_chosen_method( \WC_Order $order ): string {
			foreach ( $order->get_items( 'shipping' ) as $item ) {
				if ( is_object( $item ) && method_exists( $item, 'get_method_id' ) ) {
					return self::normalize_method_id( (string) $item->get_method_id() );
				}
			}

			return '';
		}

		/**
		 * Reads the raw posted checkout data.
		 *
		 * Returns the unslashed `$_POST`; per-field cleaning happens in
		 * {@see self::sanitize_posted_data()}. WooCommerce verifies the checkout nonce
		 * before its checkout hooks fire, so no separate nonce check is performed here.
		 *
		 * The result passes through `woodev_shipping_checkout_posted_data`, the classic
		 * counterpart of the Store API filter {@see self::store_api_posted_data()} offers: a
		 * value the form should have carried but did not (the pickup point when a theme or a
		 * field editor left the `order` section unprinted, #1556) is contributed there, so
		 * validation and saving read one and the same answer.
		 *
		 * @since 1.5.0
		 * @since 2.0.23 Passes the data through `woodev_shipping_checkout_posted_data`.
		 *
		 * @return array<string, mixed>
		 */
		protected function get_posted_data(): array {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce before its checkout hooks fire; values are cleaned in sanitize_posted_data().
			$posted = (array) wp_unslash( $_POST );

			/**
			 * Filters the raw values a classic checkout submit carries for the framework's fields.
			 *
			 * Each contributor adds only the field id it owns, and only when the form did not
			 * post that key at all: a key that was posted, even empty, is the buyer's answer.
			 *
			 * @since 2.0.23
			 *
			 * @param array<string, mixed> $posted raw values keyed by field id
			 */
			$filtered = apply_filters( 'woodev_shipping_checkout_posted_data', $posted );

			return is_array( $filtered ) ? $filtered : $posted;
		}

		/**
		 * Injects the managed fields into a WooCommerce checkout-fields array.
		 *
		 * Each managed field is placed under its own `section` descriptor key
		 * (default `'order'`). When a field already exists in WooCommerce's array it
		 * is **enhanced in place**: only the keys this framework owns (`type`, `label`,
		 * `required`, plus `options` when pre-filled) are overridden; all other WC
		 * args (`class`, `priority`, `validate`, `custom_attributes`, …) are
		 * preserved unchanged via `array_merge( $existing, $our_overrides )`.
		 *
		 * For an options-kind root field (has a callable `source`, `source_kind ===
		 * 'options'`, `depends_on === null`) the source is invoked with the current
		 * customer billing country as context to pre-fill the native `<select>`
		 * `options` map (`[ value => label ]`). Dependent and suggest-kind fields
		 * receive their options dynamically via the field-source REST endpoint and
		 * are left without a static `options` key.
		 *
		 * A Location-Provider field ({@see Field::source_location()}) is expanded by
		 * {@see self::effective_fields()} into the section(s) Rule 7b attaches it to
		 * (`docs-internal/AGENT-RULES.md`) BEFORE this loop ever runs, so this method
		 * itself stays unaware of that fan-out: it still just places one descriptor
		 * per iteration under `$field['section']`, only now iterating the expanded id
		 * set instead of the host plugin's raw declarations.
		 *
		 * The fully-merged result is passed through the forward `..._checkout_fields`
		 * filter so the host plugin can refine field args further.
		 *
		 * @since 1.5.0
		 * @since 2.0.2 Fields are grouped by their own `section`; existing WC args
		 *              are preserved (conservative merge); options-kind root fields
		 *              have their source() called to pre-fill the options map.
		 * @since 2.0.2 Iterates {@see self::effective_fields()} instead of
		 *              {@see Checkout_Fields::get_fields()} directly, so a
		 *              Location-Provider field's Rule 7b fan-out reaches WooCommerce's
		 *              checkout array under the right section(s)/id(s) (issue #458).
		 * @since 2.0.2 Re-declares a non-empty `data-input-classes` through `custom_attributes`
		 *              for a field WooCommerce would otherwise have rendered through its `state`
		 *              branch, the only branch that emits the attribute (issue #469).
		 * @since 2.0.14 An empty descriptor `label` no longer erases a non-empty label WooCommerce
		 *               already has for a native field; a non-empty descriptor label still wins
		 *               (issue #1467).
		 * @since 2.1.40 A missing native address field is re-inserted with WooCommerce's stock
		 *               `priority` and layout `class` (issue #2181).
		 * @since 2.1.40 A field the descriptor requires drops a field editor's «optional» marker
		 *               class (issue #2182).
		 *
		 * @param array<string, mixed> $checkout_fields WC checkout fields, keyed by section
		 * @param string               $section         unused override kept for BC; per-field
		 *                                              `section` key is the primary path
		 *
		 * @return array<string, mixed>
		 */
		public function inject( array $checkout_fields, string $section = 'order' ): array {
			$this->reconcile_pickup_declarations();

			$country = $this->current_country();

			// A cart with nothing to ship keeps the site's own city/settlement setup: a field the site
			// removed is not brought back, a field it kept is not made required or re-typed (#1664).
			foreach ( $this->cart_effective_fields() as $id => $field ) {
				$field_section = '' !== ( $field['section'] ?? '' ) ? (string) $field['section'] : $section;

				if ( ! isset( $checkout_fields[ $field_section ] ) || ! is_array( $checkout_fields[ $field_section ] ) ) {
					$checkout_fields[ $field_section ] = [];
				}

				// Takeover fields are owned entirely by the CLIENT: the server renders a guessed
				// country (a guest has no country yet), but the customer may see a different one,
				// so a server-side swap would mismatch the displayed country. Leave WC's native
				// field untouched here; the classic adapter converts it for the ACTUAL country on
				// load and on every `country_to_state_changed`. (No-JS falls back to WC's native
				// field — acceptable progressive enhancement.)
				if ( null !== ( $field['takeover_condition'] ?? null ) ) {
					continue;
				}

				// Build only the keys we own. `required` is touched ONLY when the descriptor is
				// opinionated, so enhancing a native WC field never silently changes its required
				// flag (Codex review P1 + re-critic):
				// - a condition-spec (array) → WC static `false` (WC must not block a blank
				// conditional field regardless of the chosen method; our validate() + store
				// gate enforce conditional requiredness instead);
				// - an explicit bool `true` → WC `required`;
				// - a default/`false` required → leave WC's own required flag UNTOUCHED (e.g.
				// turning `billing_city` into a select must not un-require it).
				$our_overrides = [
					'type'  => (string) $field['type'],
					'label' => (string) $field['label'],
				];

				// Conservative merge: start from whatever WC already has for this field,
				// then overlay only our keys — preserving validate, class, priority, etc.
				// A field somebody removed from the checkout comes back in WooCommerce's stock place.
				$existing_wc_args = $checkout_fields[ $field_section ][ $id ] ?? $this->stock_address_field_args( $id, $field_section );
				$existing_wc_args = is_array( $existing_wc_args ) ? $existing_wc_args : [];

				// An EMPTY descriptor label never erases a label WooCommerce already has
				// (issue #1467). `woocommerce_form_field()` renders a <label> only for a
				// non-empty `label`, and `address-i18n.js` writes the locale label only INTO an
				// existing <label>, so blanking a native field's label leaves the row without
				// one. A non-empty descriptor label still wins; a plugin's own field has no WC
				// label, so it keeps its empty one.
				if ( '' === $our_overrides['label'] && '' !== trim( (string) ( $existing_wc_args['label'] ?? '' ) ) ) {
					unset( $our_overrides['label'] );
				}

				if ( is_array( $field['required'] ) ) {
					$our_overrides['required'] = false;
				} elseif ( true === $field['required'] ) {
					$our_overrides['required'] = true;
				}

				// Pre-fill options for root options-kind fields (source must be callable,
				// source_kind must be 'options', depends_on must be null).
				$is_options_root = null === $field['depends_on']
					&& 'options' === ( $field['source_kind'] ?? null )
					&& is_callable( $field['source'] ?? null );

				if ( $is_options_root ) {
					$raw_options = (array) ( $field['source'] )( [ 'country' => $country ] );
					$options_map = [];
					foreach ( $raw_options as $item ) {
						if ( is_array( $item ) && isset( $item['value'], $item['label'] ) ) {
							$options_map[ (string) $item['value'] ] = (string) $item['label'];
						}
					}
					$our_overrides['options'] = $options_map;
				}

				// A `select`-type field with EMPTY options is rendered as an empty string by
				// woocommerce_form_field() — the field silently vanishes from the checkout. Ensure
				// at least a placeholder empty option so the <select> always renders (suggest
				// fields have no preset options; a takeover-true country may have no regions). The
				// classic adapter / select2 populate real options client-side.
				if ( 'select' === $our_overrides['type'] ) {
					$options = isset( $our_overrides['options'] ) && is_array( $our_overrides['options'] )
						? $our_overrides['options']
						: [];

					if ( ! array_key_exists( '', $options ) ) {
						$options = [ '' => $this->placeholder_label() ] + $options;
					}

					$our_overrides['options'] = $options;
				}

				// WooCommerce emits `data-input-classes` ONLY from the three sub-branches of
				// `case 'state':` in `woocommerce_form_field()`. Overriding `type` moves the field
				// out of that branch, so a theme's `input_class` silently stops reaching the
				// markup — and `country-select.js:103` reads that attribute off the statebox
				// before rebuilding it. Re-declare it through `custom_attributes`, which every
				// render branch interpolates (issue #469).
				//
				// An EMPTY class list is declared as a single SPACE, not as an empty string, and
				// that is WooCommerce's constraint rather than a preference: before rendering,
				// `woocommerce_form_field()` runs
				// `array_filter( (array) $args['custom_attributes'], 'strlen' )`
				// (`wc-template-functions.php:3367`, WooCommerce 11.0.1), which DROPS an
				// empty-string attribute outright. WooCommerce's own `state` branch can emit
				// `data-input-classes=""` only because it writes the attribute literally, outside
				// `custom_attributes`. A stock install always hits the empty case — WC core sets
				// no `input_class` on any address field — so declaring nothing there would leave
				// the defect exactly as it was.
				//
				// A space is equivalent to an empty string for every consumer of a class-list
				// attribute, and that was measured on the rig rather than reasoned about: with
				// `data-input-classes=" "` WooCommerce's rebuild produced `class="state_select"`,
				// byte-identical to the `""` control, and round-tripped the attribute onto the
				// element it built.
				if ( 'state' === ( $existing_wc_args['type'] ?? '' ) && 'state' !== $our_overrides['type'] ) {
					$input_classes = implode( ' ', (array) ( $existing_wc_args['input_class'] ?? [] ) );
					$wc_attributes = $existing_wc_args['custom_attributes'] ?? [];
					$wc_attributes = is_array( $wc_attributes ) ? $wc_attributes : [];

					// An attribute somebody ELSE declared wins, because that is what WooCommerce's
					// own renderer does: the `state` select branch interpolates
					// `implode( ' ', $custom_attributes )` BEFORE its literal
					// `data-input-classes="…"`, and an HTML parser keeps the FIRST of two
					// identical attributes. Overwriting here would invert that precedence for
					// every field we take over. An empty declared value is treated as absent —
					// `array_filter( …, 'strlen' )` would drop it anyway, which is the whole
					// reason this branch exists (Codex critic, PR #489).
					if ( '' === (string) ( $wc_attributes['data-input-classes'] ?? '' ) ) {
						$wc_attributes['data-input-classes'] = '' === $input_classes ? ' ' : $input_classes;
					}

					$our_overrides['custom_attributes'] = $wc_attributes;
				}

				$merged_args = array_merge( $existing_wc_args, $our_overrides );

				// A field this framework requires must not keep a field editor's «optional» mark (#2182).
				$checkout_fields[ $field_section ][ $id ] = true === $field['required']
					? Checkout_Field_Policy::require_field( $merged_args )
					: $merged_args;
			}

			/**
			 * Filters the checkout fields after the managed fields are injected.
			 *
			 * @since 1.5.0
			 *
			 * @param array<string, mixed> $checkout_fields the merged checkout fields
			 * @param string               $section         the primary section (legacy param, kept for BC)
			 */
			return (array) apply_filters( $this->hook( 'checkout_fields' ), $checkout_fields, $section );
		}

		/**
		 * WooCommerce's stock placement args (`priority`, layout `class`) for a native address field
		 * that is missing from the checkout array, so putting it back lands it in its usual place
		 * (issue #2181).
		 *
		 * A field editor that disables `billing_city` removes it from `woocommerce_billing_fields`;
		 * without `priority` the re-injected field sorts to the end of the form. Nothing else is taken
		 * from the template: `required` and `validate` would make WooCommerce refuse orders that a
		 * re-injected field accepts.
		 *
		 * @since 2.1.40
		 *
		 * @param string $id      checkout field id, e.g. `billing_state`
		 * @param string $section checkout section the field belongs to
		 *
		 * @return array<string, mixed> empty for anything that is not a native billing/shipping address field
		 */
		private function stock_address_field_args( string $id, string $section ): array {
			if ( ! in_array( $section, [ 'billing', 'shipping' ], true ) || 0 !== strpos( $id, $section . '_' ) ) {
				return [];
			}

			if ( ! function_exists( 'WC' ) || ! WC()->countries ) {
				return [];
			}

			$key  = substr( $id, strlen( $section ) + 1 );
			$args = WC()->countries->get_default_address_fields()[ $key ] ?? [];

			return array_intersect_key( $args, array_flip( [ 'priority', 'class' ] ) );
		}

		/**
		 * Returns the current WooCommerce customer billing country.
		 *
		 * Returns an empty string when WC is not available (e.g. in unit tests).
		 * Override in subclasses or test doubles to supply a specific country code
		 * without bootstrapping WooCommerce.
		 *
		 * Card #147 audit: unlike `WC()->countries`, `WC()->customer` genuinely IS
		 * request-gated — `WooCommerce::init()` only initializes it (via
		 * `wc_load_cart()`) `if ( $this->is_request( 'frontend' ) )`, and that gate
		 * excludes every REST request (gotcha
		 * `the-integration-suite-has-a-wc-session-a-rest-request-does-not`). But this
		 * method's only caller, {@see self::inject()} ← {@see self::handle_checkout_fields()},
		 * is hooked on `woocommerce_checkout_fields`, and this project's own
		 * rig measurement (gotcha `block-checkout-reads-country-locale-not-checkout-fields`,
		 * WC 11.0.1) established that the block/Store-API checkout never applies that
		 * filter at all — it fires only from the classic checkout page render and its
		 * `update_order_review` AJAX call, both squarely inside `is_request( 'frontend' )`.
		 * So the `''` branch never actually fires against a live customer; it is a
		 * unit-test-only path, not a REST/GET degradation.
		 *
		 * @since 2.0.2
		 *
		 * @return string ISO 3166-1 alpha-2 country code, or empty string.
		 */
		protected function current_country(): string {
			if ( ! function_exists( 'WC' ) || ! WC()->customer ) {
				return '';
			}

			$country = (string) WC()->customer->get_billing_country();

			// A fresh guest has no customer country yet, but WooCommerce still DISPLAYS the
			// store base country in the checkout country field. Mirror that fallback so the
			// server enhances the same country the customer actually sees (otherwise takeover
			// never applies on the initial render).
			if ( '' === $country && function_exists( 'wc_get_base_country' ) ) {
				$country = (string) wc_get_base_country();
			}

			return $country;
		}

		/**
		 * Returns the placeholder label for an empty <select> option.
		 *
		 * Mirrors WooCommerce's own "Select an option…" empty option so an enhanced select
		 * never shows a blank first row. Shared by inject() (the server-rendered option) and
		 * the JS config (`i18n.placeholder`, used by the client cascade/select2).
		 *
		 * @since 2.0.2
		 *
		 * @return string
		 */
		protected function placeholder_label(): string {
			return __( 'Select…', 'woodev-plugin-framework' );
		}

		/**
		 * Returns the list of WooCommerce country codes.
		 *
		 * Extracted so tests can supply a country list without bootstrapping WooCommerce.
		 *
		 * Card #147 audit: this guard protects only against WooCommerce being fully
		 * inactive, never a REST-vs-POST context difference. Unlike `WC()->cart` /
		 * `WC()->session` / `WC()->customer` — which `WooCommerce::init()` populates
		 * only `if ( $this->is_request( 'frontend' ) )` (`includes/class-woocommerce.php`,
		 * WC 10.4.3+; the gate excludes every REST request, see gotcha
		 * `the-integration-suite-has-a-wc-session-a-rest-request-does-not`) —
		 * `WC()->countries` is instantiated UNCONDITIONALLY in that same `init()`
		 * (`$this->countries = new WC_Countries();`), before the frontend branch, for
		 * every request type once WordPress's `init` action has fired. Both callers of
		 * this method ({@see self::inject_states()} on `woocommerce_states`,
		 * {@see self::enqueue_assets()} on `wp_enqueue_scripts`) fire strictly after
		 * `init`, so the `[]` branch is unreachable in production; it only fires in a
		 * unit test where `WC()` is undefined.
		 *
		 * @since 2.0.2
		 *
		 * @return string[]
		 */
		protected function wc_country_codes(): array {
			if ( ! function_exists( 'WC' ) || ! WC()->countries ) {
				return [];
			}

			return array_map( 'strval', array_keys( (array) WC()->countries->get_countries() ) );
		}

		/**
		 * Returns the WooCommerce store's SELLING country codes — i.e. what the
		 * merchant's "Selling location(s)" setting (`woocommerce_allowed_countries`
		 * and its `all_except`/`specific` companions) actually admits, via
		 * {@see \WC_Countries::get_allowed_countries()}. Deliberately NOT
		 * {@see self::wc_country_codes()} (every country WC knows about, ~250 of
		 * them, used for the `<select>` option list) — Task 12's arbitration needs
		 * to know what the store actually SELLS to, so a store that only sells to
		 * `RU` never gets penalized for the other 249 codes WC merely knows how to
		 * spell.
		 *
		 * Extracted (like {@see self::wc_country_codes()}) so tests can supply a
		 * selling-country list without bootstrapping WooCommerce; returns an empty
		 * array when WC is unavailable — a caller must treat that as "unknown",
		 * never as "sells nowhere" (see {@see self::maybe_suppress_wc_address_providers()}).
		 *
		 * Card #147 audit: not reachable as a live degradation — see
		 * {@see self::wc_country_codes()}'s own docblock for the proof that
		 * `WC()->countries` is set unconditionally in `WooCommerce::init()`,
		 * independent of REST vs. frontend. This method's only caller,
		 * {@see self::maybe_suppress_wc_address_providers()}, is hooked on `init:21`
		 * — strictly after WC's own `init()` callback (priority 0) — so `[]` only
		 * ever fires when WooCommerce itself is inactive.
		 *
		 * @since 2.0.2
		 *
		 * @return string[]
		 */
		protected function wc_selling_country_codes(): array {
			if ( ! function_exists( 'WC' ) || ! WC()->countries ) {
				return [];
			}

			return array_map( 'strval', array_keys( (array) WC()->countries->get_allowed_countries() ) );
		}

		/**
		 * Sanitizes posted checkout data for the managed fields.
		 *
		 * For each field, pulls its raw value from the posted data by id and runs it
		 * through the field's `sanitize_callback`, falling back to `wc_clean`. Fields
		 * absent from the post resolve to `''`.
		 *
		 * @since 1.5.0
		 * @since 2.0.2 Iterates {@see self::effective_fields()} so a Location-Provider
		 *              field's Rule 7b fan-out reads posted data under the ids
		 *              WooCommerce/the browser actually used (issue #458).
		 *
		 * @param array<string, mixed> $posted raw posted data (e.g. `$_POST`)
		 *
		 * @return array<string, mixed> clean values keyed by field id
		 */
		public function sanitize_posted_data( array $posted ): array {
			$clean = [];

			foreach ( $this->effective_fields() as $id => $field ) {
				$raw      = $posted[ $id ] ?? '';
				$callback = $field['sanitize_callback'] ?? null;

				$clean[ $id ] = is_callable( $callback ) ? $callback( $raw ) : wc_clean( $raw );
			}

			return $clean;
		}

		/**
		 * Whether WooCommerce actually kept a field on the checkout form for the given section.
		 *
		 * A seam, deliberately, rather than a bare `WC()->checkout()->get_checkout_fields()`
		 * call: mocking the `WC` function with Brain Monkey DEFINES it globally and PHP cannot
		 * un-define it, so it leaks into every later test in the process and breaks the ones
		 * that assert WooCommerce is ABSENT (gotcha `brain-monkey-function-pollution`).
		 * Overriding a method costs a subclass and pollutes nothing — the same reason
		 * {@see self::wc_customer()} exists.
		 *
		 * Reads {@see \WC_Checkout::get_checkout_fields()}, which memoizes PER REQUEST. This
		 * method's only caller, {@see self::validate()}, runs from `handle_checkout_process()`
		 * (on `woocommerce_after_checkout_validation`) and `process()` (on
		 * `woocommerce_checkout_order_processed`) — both strictly AFTER
		 * `WC_Checkout::process_checkout()`'s OWN first call to `get_posted_data()` →
		 * `get_checkout_fields()` has already applied `woocommerce_checkout_fields` (our own
		 * {@see self::inject()}) and cached the result; `validate_checkout()` reuses that cache
		 * and never re-applies the filter (verified call order — see
		 * {@see \Woodev\Framework\Shipping\Checkout\Checkout_Field_Policy::merge_chosen_shipping_methods()}'s
		 * own docblock for the exact `WC_Checkout::process_checkout()` sequence this rests on).
		 * So this read is safe despite `inject()` being hooked on the very filter whose cached
		 * result it reads: by the time `validate()` calls this, the filter has already run for
		 * this request and will not run again.
		 *
		 * WC unavailable → presence is UNKNOWN, and the lean is NOT rendered: an un-enforced
		 * required field is recoverable, an order that can never be placed is not (issue #708).
		 *
		 * @since 2.0.2
		 *
		 * @param string $id      field id as WooCommerce keys its checkout fields
		 * @param string $section WC fieldset key (e.g. `'billing'`, `'shipping'`, `'order'`)
		 *
		 * @return bool
		 */
		protected function field_rendered_by_woocommerce( string $id, string $section ): bool {
			if ( ! function_exists( 'WC' ) || ! method_exists( WC(), 'checkout' ) || ! WC()->checkout() ) {
				return false;
			}

			$fields = WC()->checkout()->get_checkout_fields( $section );

			return is_array( $fields ) && array_key_exists( $id, $fields );
		}

		/**
		 * Validates sanitized field values, blocking checkout on any failure.
		 *
		 * A required field that is blank fails. A field whose `validate_callback` returns
		 * `false` or a {@see \WP_Error} fails. Every failure adds a WooCommerce error
		 * notice — which halts checkout — and the method returns `false` overall.
		 *
		 * The `required` descriptor is first passed through
		 * {@see Checkout_Config::resolve_required()} — a no-op unless it carries the
		 * `is_pickup_method` sentinel (issue #709; see
		 * {@see \Woodev\Framework\Shipping\Checkout\Presets\Pickup_Field::create()}) — then
		 * resolved via {@see Checkout_Condition::is_required()} which handles both plain
		 * booleans and conditional condition-spec arrays (A2 gating).
		 * Pass `$state` with the runtime context (chosen shipping method, billing country) so
		 * condition-spec `required` values can be evaluated correctly.
		 *
		 * A field carrying a `takeover_condition` is deliberately left OFF the WooCommerce form
		 * by {@see self::inject()} — "takeover fields are owned entirely by the CLIENT" (see
		 * that method's own docblock). Enforcing `required` on such a field regardless made
		 * checkout permanently unblockable whenever nobody actually rendered it (issue #708):
		 * the client-side takeover can fail to apply (its condition is FALSE for this country),
		 * and separately WooCommerce's own per-field visibility settings (e.g.
		 * `woocommerce_checkout_company_field = hidden`) can remove the field regardless of
		 * anything this framework decided. So a takeover field's `required` is enforced ONLY
		 * when BOTH hold:
		 *  1. OWNERSHIP — its `takeover_condition` evaluates `true` for this submit's country
		 *     (the same `['country' => ...]` context shape {@see self::inject_states()} builds);
		 *  2. PRESENCE — {@see self::field_rendered_by_woocommerce()} confirms WooCommerce
		 *     actually kept the field for its section.
		 * Either failing skips the required check for that field only; it still runs its
		 * `validate_callback` as normal. A field WITHOUT a `takeover_condition` is injected by
		 * `inject()` and present by construction — this guard never touches it, so its
		 * behaviour is unchanged.
		 *
		 * After the per-field loop an independent pickup backstop runs when
		 * {@see set_requires_pickup_methods()} has been called: if the chosen method is one of
		 * the declared pickup methods AND a pickup-slot field's value is blank, checkout is
		 * blocked regardless of that field's condition-spec. EVERY declared slot is checked,
		 * not just the first one found ({@see self::pickup_slot_fields()}, issue #325) — see
		 * that method for what in this layer is still single-package on purpose, and where a
		 * package dimension would go.
		 *
		 * The backstop skips its OWN notice when the per-field loop already added a
		 * required-field error for that exact pickup field id (measured duplication, #299/#134:
		 * a `Pickup_Field` preset's condition-spec and `set_requires_pickup_methods()` are normally
		 * driven by the same method-id list, so both mechanisms catch the same blank field on the
		 * same submit). It still fires alone whenever the per-field loop did NOT catch the field —
		 * e.g. `set_requires_pickup_methods()`'s id list and the descriptor's own condition-spec
		 * `value` list are two independently host-supplied lists that nothing keeps in sync: a
		 * method id can be present in `requires_pickup_methods` while absent from the condition-spec,
		 * so the per-field loop's strict `in` comparison never trips that field's `required` gate even
		 * though this backstop's own {@see chosen_method_matches()} check matches — that divergence is
		 * the backstop's actual reason to exist, so this guard never suppresses it as a class, only the
		 * field-id-exact repeat.
		 *
		 * This guard only dedupes OUR OWN two notices (the per-field loop and the backstop). A field
		 * declared with a plain-bool `required` (no condition-spec, no pickup backstop involved) still
		 * gets both WC's own native "is a required field" notice — via {@see inject()}'s WC `required`
		 * flag — AND this method's own {@see required_message()} notice; that duplication class is not
		 * addressed here.
		 *
		 * @since 1.5.0
		 * @since 2.0.2 Added `$state` parameter for conditional-required (A2) evaluation.
		 * @since 2.0.2 Added independent pickup backstop guard.
		 * @since 2.0.2 Backstop notice suppressed when the per-field loop already reported the
		 *              same field id blank-and-required (#299, #134).
		 * @since 2.0.2 Backstop enforces EVERY declared pickup slot instead of only the first
		 *              one found (#325).
		 * @since 2.0.2 Iterates {@see self::effective_fields()} instead of
		 *              {@see Checkout_Fields::get_fields()} directly, so a Location-Provider
		 *              field's Rule 7b fan-out is validated under the ids it actually attaches
		 *              to (issue #458).
		 * @since 2.0.2 A takeover field's `required` is now enforced only when its condition
		 *              owns the field AND WooCommerce actually rendered it (issue #708).
		 *
		 * @param array<string, mixed> $values clean values keyed by field id
		 * @param array<string, mixed> $state  flat checkout-state map, e.g.
		 *                                     `['chosen_shipping_method' => 'carrier_pickup', 'country' => 'RU']`
		 *
		 * @return bool true when every field is valid; false when any field blocks checkout
		 */
		public function validate( array $values, array $state = [] ): bool {
			$valid              = true;
			$blank_required_ids = [];

			// A cart with nothing to ship owes no delivery address, so no Location-Provider field (#1664).
			foreach ( $this->cart_effective_fields() as $id => $field ) {
				$value    = $values[ $id ] ?? '';
				$required = Checkout_Condition::is_required( Checkout_Config::resolve_required( $field['required'] ), $state );

				if ( $required && null !== $field['takeover_condition'] ) {
					$owns_field = (bool) ( $field['takeover_condition'] )( [ 'country' => (string) ( $state['country'] ?? '' ) ] );
					$required   = $owns_field && $this->field_rendered_by_woocommerce( $id, (string) $field['section'] );
				}

				if ( $required && self::is_blank( $value ) ) {
					$this->add_error( self::required_message( $field ) );
					$blank_required_ids[ $id ] = true;
					$valid                     = false;
					continue;
				}

				$callback = $field['validate_callback'] ?? null;

				if ( self::is_blank( $value ) || ! is_callable( $callback ) ) {
					continue;
				}

				$result = $callback( $value, $field );

				if ( false === $result || $result instanceof \WP_Error ) {
					$message = $result instanceof \WP_Error ? (string) $result->get_error_message() : self::invalid_message( $field );
					$this->add_error( $message );
					$valid = false;
				}
			}

			// Independent pickup backstop: runs after the per-field loop regardless of spec.
			// `null` (never called set_requires_pickup_methods()) derives the list from
			// Checkout_Config::pickup_method_ids() instead of leaving the backstop off
			// (issue #709) — resolved HERE, lazily, every validate() call, never cached at
			// construction time.
			$requires_pickup_methods = $this->requires_pickup_methods ?? Checkout_Config::pickup_method_ids();

			if ( [] !== $requires_pickup_methods ) {
				$chosen = (string) ( $state['chosen_shipping_method'] ?? '' );

				if ( self::chosen_method_matches( $chosen, $requires_pickup_methods ) ) {
					foreach ( $this->pickup_slot_fields() as $pickup_field ) {
						$pickup_value = $values[ $pickup_field['id'] ] ?? '';

						if ( ! self::is_blank( $pickup_value ) ) {
							continue;
						}

						$valid = false;

						// Already reported by the per-field loop above — do not repeat the same
						// failure as a second notice (measured duplication, see method docblock).
						if ( ! isset( $blank_required_ids[ $pickup_field['id'] ] ) ) {
							$supplied = self::supplied_required_message( $pickup_field );

							/*
							 * Its OWN wording, deliberately not the per-field message (#327):
							 * this branch fires precisely when the field's own condition-spec
							 * did NOT match the chosen method, so it is the one that can say
							 * why a point is needed at all. Both dropped «значение поля» —
							 * the control here is a button, and there is no field to fill in.
							 * A plugin-supplied message still wins, because it is a statement
							 * about the field rather than about this code path.
							 */
							$this->add_error(
								'' !== $supplied
									? $supplied
									: __(
										'This shipping method requires you to choose a pickup point.',
										'woodev-plugin-framework'
									)
							);
						}
					}
				}
			}

			return $valid;
		}

		/**
		 * Every field declared as a pickup slot ({@see Field::pickup_slot()}), in declaration
		 * order.
		 *
		 * ONE SLOT IS A CONFIGURATION OUTCOME HERE, NOT AN ASSUMPTION (issue #325). Every
		 * plugin in production today declares exactly one, so this list has exactly one entry
		 * — but nothing in this method, in {@see validate()}'s backstop above, or in
		 * `checkout-field-classic.js`'s own `placeSlots()` (which has always mounted a trigger
		 * per declared slot) depends on that. Until #325 the backstop took the FIRST slot and
		 * stopped: a second declared slot was mounted client-side and then silently never
		 * validated, which is the exact shape of a hidden "one" the issue asks to remove.
		 *
		 * WHAT IS STILL SINGLE, DELIBERATELY, AND WHERE IT WOULD BE EXTENDED. A multi-package
		 * cart is NOT built (operator decision, 16.08.2026 — YAGNI, no consumer), and two
		 * places genuinely still carry one package's worth of state. Both are named here so
		 * the next reader recognises an accepted limit rather than an oversight to "fix":
		 *
		 * - {@see \Woodev\Framework\Shipping\Pickup\Pickup_Handler} persists ONE point to the
		 *   order, through the single logical field id the plugin wired. A package dimension
		 *   would be an addition to that key map, not a change to this layer.
		 * - {@see \Woodev\Framework\Shipping\Pickup\Pickup_Selection}'s session map is keyed
		 *   `[locality][type]`, which is already parameterised and already holds many entries
		 *   at once; a package would be a third key there, and the eviction cap it already
		 *   applies would carry over unchanged.
		 *
		 * The filter below is the boundary seam the issue asks for — a domain can add, remove
		 * or reorder the slots this backstop enforces without touching the field declarations
		 * themselves. Left in place with no consumer on purpose: an extension point is not
		 * gated on someone already using it.
		 *
		 * @since 2.0.2
		 *
		 * @return array<int, array<string, mixed>> Normalized descriptors, list-indexed.
		 */
		private function pickup_slot_fields(): array {
			$slots = [];

			foreach ( $this->fields->get_fields() as $field ) {
				if ( ! empty( $field['is_pickup_slot'] ) ) {
					$slots[] = $field;
				}
			}

			/**
			 * Filters the pickup-slot fields the checkout backstop enforces.
			 *
			 * @since 2.0.2
			 *
			 * @param array<int, array<string, mixed>> $slots  Normalized field descriptors, in
			 *                                                 declaration order.
			 * @param array<string, array<string, mixed>> $fields Every normalized field descriptor,
			 *                                                    keyed by id.
			 */
			$filtered = apply_filters( 'woodev_checkout_pickup_slot_fields', $slots, $this->fields->get_fields() );

			// A filter that returns something unusable leaves the framework's own answer
			// standing — the backstop exists to BLOCK a checkout, and a malformed filter
			// return must never be the reason it silently stops doing that. Entries are
			// checked for the ONE key this backstop actually dereferences, so a half-built
			// descriptor is dropped rather than warned about mid-validation.
			if ( ! is_array( $filtered ) ) {
				return $slots;
			}

			return array_values(
				array_filter(
					$filtered,
					static function ( $slot ): bool {
						return is_array( $slot ) && isset( $slot['id'] ) && '' !== (string) $slot['id'];
					}
				)
			);
		}

		/**
		 * Reconciles the two pickup-declaration mechanisms this class alone can see —
		 * {@see Presets\Pickup_Field}'s per-field condition-spec and
		 * {@see self::$requires_pickup_methods}'s backstop list — against the framework's
		 * single source of truth, {@see Checkout_Config::pickup_method_ids()} (issue #709).
		 * Fires `_doing_it_wrong()` on any mismatch; silent when every mechanism agrees.
		 *
		 * REWRITTEN FOR #736: the original #709 check compared THIS HANDLER's declared
		 * ids against the truth by SET EQUALITY. On a shop running two or more Woodev
		 * shipping plugins — the ordinary production arrangement — every handler legally
		 * declares only its OWN methods, a strict subset of the fleet-wide truth, so
		 * equality never held and the check fired on every checkout. Ownership cannot be
		 * inferred from anything a handler holds (`$hook_prefix` is a free-form
		 * constructor arg, unrelated to the plugin id string {@see Checkout_Config} would
		 * need to filter by), so this now checks two things a single handler genuinely
		 * CAN know without any ownership information:
		 *
		 *  (a) SOUNDNESS — every id this handler declares, in the Pickup_Field list and in
		 *      an explicit backstop, must be a MEMBER of the truth (a subset check, not
		 *      equality). An id that is not a real pickup method at all — a typo, or a
		 *      pickup button wired to a non-pickup method — is a genuine defect.
		 *  (b) AGREEMENT — this handler's own two mechanisms must agree WITH EACH OTHER:
		 *      the Pickup_Field id list vs. an EXPLICIT `set_requires_pickup_methods()`
		 *      list. Only applies when the backstop was explicitly set — an unset backstop
		 *      derives from the fleet-wide truth by design (see {@see validate()}'s own
		 *      backstop resolution), so it is not a per-plugin "declaration" to compare.
		 *
		 * WHAT THIS CANNOT CATCH: since #709 both mechanisms above DEFAULT to the derived
		 * truth (a plugin that never supplies an explicit list cannot diverge from it by
		 * construction), so a mismatch here only ever means a plugin supplied an EXPLICIT
		 * list that is unsound or that disagrees with its own other mechanism. Dropped by
		 * #736: the old "handler's ids equal the WHOLE fleet" requirement caught one real
		 * class of defect this rewrite cannot — a plugin that has a pickup method it
		 * declared to NEITHER mechanism at all (nothing here would notice a pickup method
		 * that is simply never wired to a Pickup_Field or a backstop entry). Catching that
		 * would need OWNERSHIP information — which plugin a given truth id belongs to —
		 * that no handler currently exposes (see #736's own investigation notes); a
		 * follow-up card names that seam if it becomes worth building. The fourth
		 * mechanism, {@see \Woodev\Framework\Shipping\Pickup\Selection_Scope::type_for_method()},
		 * is plugin-owned and cannot be derived at all — it is reconciled separately, in
		 * {@see \Woodev\Framework\Shipping\Pickup\Pickup_Handler}, against the same truth,
		 * for the one method id a request can actually observe (the currently chosen one).
		 *
		 * AN EXPLICIT `set_requires_pickup_methods( [] )` IS NOT A DIVERGENCE. The backstop
		 * is an optional redundant safety net ({@see self::set_requires_pickup_methods()}'s
		 * own docblock: "when set..."); a plugin that explicitly turns it off has made a
		 * deliberate choice, not forgotten to keep a list in sync, so an empty explicit list
		 * is exempt from the agreement check regardless of what the field list says.
		 *
		 * EMPTY TRUTH IS SKIPPED, NOT FLAGGED. {@see Checkout_Config::pickup_method_ids()}
		 * returns `[]` when WooCommerce's shipping subsystem is unavailable — its own
		 * guard, deliberately, for the unit suite. Reconciling against a truth this
		 * process could not read would flag every declared id as unsound, which is a false
		 * positive about the environment, not the plugin's declarations.
		 *
		 * Gated on `WP_DEBUG` and on running at most ONCE PER REQUEST PER HANDLER IDENTITY
		 * (keyed by {@see self::plugin_id()}) — never on a normal production checkout, and
		 * never spamming the log once per `inject()` call (this runs on every
		 * `woocommerce_checkout_fields` pass, including AJAX totals refreshes) — while still
		 * checking EVERY plugin's handler once, not only the first one built (#736; the
		 * original #709 gate was a single process-wide bool, so only the first handler
		 * constructed in a request was ever reconciled).
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Compares subset-membership and cross-mechanism agreement instead of
		 *              set equality against the fleet-wide truth, skips an unreadable
		 *              (empty) truth, and reconciles every handler identity once per
		 *              request instead of only the first one built (#736).
		 *
		 * @return void
		 */
		private function reconcile_pickup_declarations(): void {
			$plugin_id = $this->plugin_id();

			if ( ! empty( self::$pickup_declarations_reconciled[ $plugin_id ] ) || ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
				return;
			}

			self::$pickup_declarations_reconciled[ $plugin_id ] = true;

			$truth = Checkout_Config::pickup_method_ids();

			if ( [] === $truth ) {
				// Cannot reconcile against a truth this process could not read.
				return;
			}

			$field_ids = [];
			foreach ( $this->pickup_slot_fields() as $slot ) {
				$resolved = Checkout_Config::resolve_required( $slot['required'] ?? false );

				if ( is_array( $resolved ) && 'in' === ( $resolved['operator'] ?? '' ) && is_array( $resolved['value'] ?? null ) ) {
					foreach ( $resolved['value'] as $id ) {
						$field_ids[] = (string) $id;
					}
				}
			}
			$field_ids = array_values( array_unique( $field_ids ) );

			$explicit_backstop = null !== $this->requires_pickup_methods;
			$backstop_ids      = $this->requires_pickup_methods ?? $truth;

			$unsound_ids = array_values(
				array_unique(
					array_merge(
						array_diff( $field_ids, $truth ),
						$explicit_backstop ? array_diff( $backstop_ids, $truth ) : []
					)
				)
			);

			$disagree = $explicit_backstop && [] !== $backstop_ids && ! self::ids_match( $field_ids, $backstop_ids );

			if ( [] === $unsound_ids && ! $disagree ) {
				return;
			}

			$messages = [];

			if ( [] !== $unsound_ids ) {
				$messages[] = sprintf(
					'declares pickup method id(s) [%s] that are not a registered pickup method (see Shipping_Method::is_pickup_shipping()).',
					implode( ', ', $unsound_ids )
				);
			}

			if ( $disagree ) {
				$messages[] = sprintf(
					'the Pickup_Field id list [%1$s] and set_requires_pickup_methods() [%2$s] disagree.',
					implode( ', ', $field_ids ),
					implode( ', ', $backstop_ids )
				);
			}

			_doing_it_wrong(
				'Woodev\\Framework\\Shipping\\Checkout\\Checkout_Handler',
				sprintf(
					'Pickup-method declarations for plugin "%1$s" are unsound (issue #736): %2$s',
					$plugin_id,
					implode( ' ', $messages )
				),
				'2.0.2'
			);
		}

		/**
		 * Whether two method-id lists name the same SET of ids — order- and
		 * duplicate-insensitive, since none of the three mechanisms
		 * {@see self::reconcile_pickup_declarations()} compares guarantees either.
		 *
		 * @since 2.0.2
		 *
		 * @param string[] $a
		 * @param string[] $b
		 *
		 * @return bool
		 */
		private static function ids_match( array $a, array $b ): bool {
			$normalize = static function ( array $ids ): array {
				$ids = array_values( array_unique( array_map( 'strval', $ids ) ) );
				sort( $ids );

				return $ids;
			};

			return $normalize( $a ) === $normalize( $b );
		}

		/**
		 * Determines whether a chosen shipping method value matches any of the given method ids.
		 *
		 * WooCommerce passes the method value as either `method_id` (bare, when only one instance
		 * is configured) or `method_id:instance_id` (when multiple instances exist). This helper
		 * matches both shapes so plugins only need to register the base method id.
		 *
		 * `public` (2.0.2, issue #362 pickup-required-relaxation fix):
		 * {@see \Woodev\Framework\Shipping\Checkout\Checkout_Field_Policy::pickup_method_chosen()}
		 * reuses this SAME matcher server-side, against
		 * {@see \Woodev\Framework\Shipping\Checkout\Checkout_Config::pickup_method_ids()}, so a
		 * `hide_for_pickup` field is relaxed under the exact same "chosen method names a pickup
		 * id" rule this class already uses for pickup-slot requiredness — single-sourced rather
		 * than re-implemented.
		 *
		 * @since 2.0.2
		 *
		 * @param string   $chosen The `chosen_shipping_method` value from checkout state.
		 * @param string[] $ids    Method ids to match against (base ids without instance suffix).
		 *
		 * @return bool True when `$chosen` is or starts with one of the given ids.
		 */
		public static function chosen_method_matches( string $chosen, array $ids ): bool {
			foreach ( $ids as $id ) {
				if ( $chosen === $id || 0 === strpos( $chosen, $id . ':' ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * The pickup-slot field ids that must NOT be persisted for a given chosen method.
		 *
		 * Server-side half of issue #745 — the classic checkout only HIDES an out-of-scope
		 * pickup slot's hidden input (`checkout-field-classic.js`'s `placeSlot()`), never
		 * `disabled`, so `form.checkout.serialize()` still submits it
		 * ({@see self::save()}'s own docblock, and the client half is deliberately out of
		 * scope here — gotcha
		 * `the-checkout-required-rule-has-two-halves-and-fixing-one-leaves-the-other`).
		 *
		 * REUSES {@see self::validate()}'s own backstop predicate verbatim rather than
		 * inventing a second one: the same `$requires_pickup_methods` list
		 * ({@see self::set_requires_pickup_methods()}, falling back lazily to
		 * {@see Checkout_Config::pickup_method_ids()} on every call — issue #709, never
		 * cached at construction) and the same {@see self::chosen_method_matches()} matcher.
		 * When that list is empty, this returns `[]` too — exactly like `validate()`'s own
		 * `[] !== $requires_pickup_methods` gate leaves its backstop off entirely, this
		 * leaves persistence untouched rather than guessing at staleness with no known list.
		 *
		 * KNOWN LIMIT, not fixed here: `Checkout_Config::pickup_method_ids()` is FLEET-wide,
		 * so a plugin that never calls `set_requires_pickup_methods()` gets a fallback list
		 * that also contains OTHER carriers' pickup method ids. A two-carrier store is then
		 * only correctly covered when each handler declares its own ids explicitly.
		 * Deriving a handler's OWN methods was measured impossible in s113:
		 * {@see \Woodev\Framework\Shipping\Shipping_Method::get_plugin()} is
		 * `abstract protected`, and a handler's `$plugin_id` (`hook_prefix`) token has no
		 * derivable relation to a plugin id (`woodev_realistic_shipping` vs.
		 * `woodev-realistic-shipping`) — not re-attempted here.
		 *
		 * @since 2.0.2
		 *
		 * @param string $chosen_shipping_method the chosen method for this submit (bare id,
		 *                                        or `id:instance_id`)
		 *
		 * @return string[] pickup-slot field ids whose posted value must be dropped
		 */
		private function stale_pickup_field_ids( string $chosen_shipping_method ): array {
			$requires_pickup_methods = $this->requires_pickup_methods ?? Checkout_Config::pickup_method_ids();

			if ( [] === $requires_pickup_methods || self::chosen_method_matches( $chosen_shipping_method, $requires_pickup_methods ) ) {
				return [];
			}

			$ids = [];

			foreach ( $this->pickup_slot_fields() as $pickup_field ) {
				$ids[] = (string) $pickup_field['id'];
			}

			return $ids;
		}

		/**
		 * Drops every stale pickup-slot value ({@see self::stale_pickup_field_ids()}) from a
		 * clean values map, keyed by field id — a non-pickup-slot field is never touched.
		 *
		 * @since 2.0.2
		 *
		 * @param array<string, mixed> $values                 clean values keyed by field id
		 * @param string               $chosen_shipping_method the chosen method for this submit
		 *
		 * @return array<string, mixed> $values with stale pickup-slot entries removed
		 */
		private function drop_stale_pickup_values( array $values, string $chosen_shipping_method ): array {
			foreach ( $this->stale_pickup_field_ids( $chosen_shipping_method ) as $id ) {
				unset( $values[ $id ] );
			}

			return $values;
		}

		/**
		 * Saves the managed field values onto the order (HPOS-safe) and fires the checkout
		 * save hooks.
		 *
		 * The writes themselves live in {@see self::persist_values()} — the hook-free
		 * persistence core the admin order editor reuses. This method is the CHECKOUT
		 * wrapper around it: it adds the per-field `checkout_field_saved` hook (fired right
		 * after each field's write, so a listener sees the order exactly as it stood at that
		 * moment) and the final `checkout_data_saved` hook, so plugins can react to saved
		 * data. Those two hooks are part of the installed-site contract and stay
		 * CHECKOUT-ONLY: an admin save must never fire them.
		 *
		 * Fields whose id is a native WooCommerce address key (starts with `billing_` or
		 * `shipping_`) are skipped — WooCommerce already persists those as core order
		 * properties; writing them again as plugin meta double-stores the value and causes
		 * drift after edits/refunds. See {@see self::is_native_wc_field()}.
		 *
		 * A pickup-slot field whose OWN method does not match the chosen shipping method
		 * (issue #745) is dropped from `$values` before the loop even starts — so it is
		 * skipped by `persist_field()` exactly like an absent key, and it never reaches the
		 * per-field `checkout_field_saved` hook or the final `checkout_data_saved` payload
		 * either; those two hooks are part of the same contract as order meta, and leaving
		 * the stale value in them would only move the bug into a plugin's hook consumer.
		 * `$chosen_shipping_method` defaults to `null` so this stays self-sufficient for a
		 * direct call ({@see self::save()} is `public`, and {@see self::process()} is not
		 * its only caller): `null` derives the method itself from `$_POST` via
		 * {@see self::chosen_shipping_method()} — the post alone, never the session fallback
		 * the submit validation reads ({@see self::placed_method_id()}). `process()` instead passes
		 * the method it already resolved from `$posted`, so both entry points agree without
		 * a second `$_POST` read. That `$_POST` derivation only runs when this handler has
		 * declared at least one pickup-slot field at all — a handler with none can never
		 * have a stale pickup value to drop, so a direct `save()` call never pays for (or
		 * depends on) `$_POST` being readable when it has nothing to check.
		 *
		 * @since 1.5.0
		 * @since 2.0.2 Native WC address fields (`billing_*` / `shipping_*`) are skipped.
		 * @since 2.0.2 Iterates {@see self::effective_fields()} instead of
		 *              {@see Checkout_Fields::get_fields()} directly. A Location-Provider
		 *              field's Rule 7b fan-out only ever produces `billing_*`/`shipping_*`
		 *              ids, so {@see self::is_native_wc_field()} still skips every variant
		 *              here — this loop never persists plugin meta for one (issue #458).
		 * @since 2.0.2 A pickup-slot field whose own method was not chosen is dropped
		 *              before persistence and before both save hooks (issue #745).
		 * @since 2.0.2 The writes moved into {@see self::persist_values()} (#964); behaviour,
		 *              hook order and payloads are unchanged.
		 * @since 2.1.9 A `null` method is read from the order's own shipping line first, `$_POST`
		 *              only when the order has none (#1817).
		 *
		 * @param \WC_Order|int        $order                  order object or id to save onto
		 * @param array<string, mixed> $values                 clean values keyed by field id
		 * @param string|null          $chosen_shipping_method the chosen method for this
		 *                                                     submit, or `null` to derive it
		 *                                                     from `$_POST`
		 *
		 * @return void
		 */
		public function save( $order, array $values, ?string $chosen_shipping_method = null ): void {
			$chosen = $chosen_shipping_method;

			if ( null === $chosen ) {
				$chosen = [] !== $this->pickup_slot_fields() ? self::order_chosen_method( $order, $this->chosen_shipping_method() ) : '';
			}

			$values = $this->persist_values(
				$order,
				$values,
				$chosen,
				function ( string $id, $value ) use ( $order ): void {
					/**
					 * Fires after a single checkout field value is saved to the order.
					 *
					 * @since 1.5.0
					 *
					 * @param \WC_Order|int $order the order saved onto
					 * @param string        $id    the field id (also the order-meta key)
					 * @param mixed         $value the saved value
					 */
					do_action( $this->hook( 'checkout_field_saved' ), $order, $id, $value );
				}
			);

			/**
			 * Fires after all managed checkout fields are saved to the order.
			 *
			 * @since 1.5.0
			 *
			 * @param \WC_Order|int        $order  the order saved onto
			 * @param array<string, mixed> $values the saved values keyed by field id
			 */
			do_action( $this->hook( 'checkout_data_saved' ), $order, $values );
		}

		/**
		 * The persistence core: marks the order as its carrier's ({@see \Woodev\Framework\Shipping\Order\Order_Marker}, #967) and
		 * writes the managed field values onto it — no hooks, no `$_POST`, no session, no notices.
		 *
		 * The marker is part of the core so classic checkout, Store API checkout and the admin
		 * order editor all mark the same way: it is written for the carrier(s) whose shipping
		 * method is on the order (none for another carrier's or a free-shipping order — this
		 * runs for every order, once per active carrier plugin), through the carrier's own
		 * writer, before any field is written.
		 *
		 * Takes explicit input, so every caller that has already decided WHAT to write can
		 * share the one write path: {@see self::save()} (the checkout wrapper, which adds
		 * the checkout hooks around it) and the admin order editor. Persists each value
		 * under the field id as the order-meta key via {@see self::persist_field()} →
		 * {@see \Woodev_Order_Compatibility::update_order_meta()} (the only persistence
		 * path, so HPOS and classic post-meta stores are both covered), skipping native
		 * WooCommerce address fields ({@see self::is_native_wc_field()}) and dropping every
		 * stale pickup-slot value first ({@see self::drop_stale_pickup_values()}, issue #745).
		 *
		 * `$after_field` runs right after each field's write, before the next field is
		 * written — the seam {@see self::save()} uses to fire `checkout_field_saved` at the
		 * exact moment the checkout always did. A caller with no per-field notification
		 * passes nothing.
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order|int        $order                  order object or id to save onto
		 * @param array<string, mixed> $values                 clean values keyed by field id
		 * @param string               $chosen_shipping_method the chosen method (bare, or
		 *                                                     `id:instance_id`); only read
		 *                                                     when this handler declares a
		 *                                                     pickup-slot field
		 * @param callable|null        $after_field            `fn( string $id, mixed $value ): void`
		 * @param array<string, mixed> $marker_context         overrides for the carrier-marker writer's
		 *                                                     context — `rate`, `fields`, `pickup_point`,
		 *                                                     `carrier_fields`; see
		 *                                                     {@see \Woodev\Framework\Shipping\Order\Order_Marker::mark_order()}. Checkout
		 *                                                     passes nothing (the rate is read back from the
		 *                                                     order's shipping line, `fields` is `$values`);
		 *                                                     the admin order editor passes what it holds,
		 *                                                     plus `refresh => true` when it re-saves an
		 *                                                     order (the writers run again).
		 *
		 * @return array<string, mixed> `$values` after the stale pickup-slot entries were removed —
		 *                              what a caller announces as "the saved values"
		 */
		public function persist_values( $order, array $values, string $chosen_shipping_method, ?callable $after_field = null, array $marker_context = [] ): array {
			if ( [] !== $this->pickup_slot_fields() ) {
				$values = $this->drop_stale_pickup_values( $values, $chosen_shipping_method );
			}

			// The carrier marker (#967) goes first, so nothing below — and no `checkout_*` listener —
			// sees a carrier order that the orders page could not yet find.
			// `refresh` is not part of the writer's context but the marker's own switch: an order
			// being RE-saved by the admin editor must re-run the writers, because a marker derived
			// from the chosen rate has to follow the edit. Checkout never sets it.
			$refresh_marker = ! empty( $marker_context['refresh'] );
			unset( $marker_context['refresh'] );

			( new \Woodev\Framework\Shipping\Order\Order_Marker() )->mark_order( $order, array_merge( [ 'fields' => $values ], $marker_context ), $refresh_marker );

			foreach ( $this->effective_fields() as $id => $field ) {
				if ( ! array_key_exists( $id, $values ) ) {
					continue;
				}

				// Skip native WC address fields — WooCommerce already persists these as core
				// order properties; adding our own meta would double-store and cause drift.
				if ( $this->is_native_wc_field( $id ) ) {
					continue;
				}

				$this->persist_field( $order, $id, $values[ $id ] );

				if ( null !== $after_field ) {
					$after_field( $id, $values[ $id ] );
				}
			}

			return $values;
		}

		/**
		 * The pickup-slot field ids this handler declares — where a chosen pickup point's id
		 * lives among the managed field values (the admin order editor, #968, puts the point
		 * it was handed under them before {@see self::persist_values()}).
		 *
		 * @since 2.0.2
		 *
		 * @return string[]
		 */
		public function pickup_field_ids(): array {
			return array_map(
				static function ( array $field ): string {
					return (string) $field['id'];
				},
				$this->pickup_slot_fields()
			);
		}

		/**
		 * Reads this handler's managed field values back from an order — the inverse of
		 * {@see self::persist_values()}: every non-native field with a stored, non-empty value,
		 * keyed by field id. Native WooCommerce address fields are order properties, not meta,
		 * and are read from the order's own getters by the caller.
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order $order the order.
		 * @return array<string, mixed>
		 */
		public function read_values( \WC_Order $order ): array {
			$values = [];

			foreach ( $this->effective_fields() as $id => $field ) {
				if ( $this->is_native_wc_field( (string) $id ) ) {
					continue;
				}

				$value = \Woodev_Order_Compatibility::get_order_meta( $order, (string) $id );

				if ( is_scalar( $value ) && '' !== (string) $value ) {
					$values[ (string) $id ] = $value;
				}
			}

			return $values;
		}

		/**
		 * Announces that the admin order editor saved an order for this carrier plugin.
		 *
		 * The three `checkout_*` hooks stay CHECKOUT-ONLY — plugins listening to them must never
		 * see an admin save (#710 spec D4) — so the admin path has its own, built with the SAME
		 * prefix rule {@see self::hook()} applies: `woodev_shipping_{prefix}_admin_order_saved`.
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order            $order   the saved order.
		 * @param array<string, mixed> $values  the managed field values that were written.
		 * @param array<string, mixed> $context what the editor was handed: `rate`, `pickup_point`,
		 *                                      `carrier_fields`, and `is_update`.
		 * @return void
		 */
		public function announce_admin_order_saved( \WC_Order $order, array $values, array $context ): void {
			/**
			 * Fires after the admin order editor created or updated an order of this carrier.
			 *
			 * @since 2.0.2
			 *
			 * @param \WC_Order            $order   the saved order
			 * @param array<string, mixed> $values  the managed field values written
			 * @param array<string, mixed> $context `rate`, `pickup_point`, `carrier_fields`, `is_update`
			 */
			do_action( $this->hook( 'admin_order_saved' ), $order, $values, $context );
		}

		/**
		 * Runs posted data through the full sanitize → validate → save pipeline.
		 *
		 * Returns `false` without saving when validation blocks checkout, so the caller
		 * can abort the order. On success the values are persisted through
		 * {@see self::commit_values()} and a final forward hook fires.
		 *
		 * A pickup-slot field whose own method was not chosen (issue #745) is dropped via
		 * {@see self::drop_stale_pickup_values()} AFTER `validate()` returns — validate()
		 * itself still sees the raw sanitized `$values`, so a dropped value can never turn
		 * into a validation error it did not already produce on its own; only what gets
		 * persisted, and what the `checkout_processed` payload below carries, changes.
		 *
		 * @since 1.5.0
		 * @since 2.0.2 Builds a `$state` map from the `$posted` data and threads it through
		 *              `validate()` for consistent conditional-required evaluation at save time.
		 * @since 2.0.2 Drops stale pickup-slot values before `save()` and before the
		 *              `checkout_processed` payload (issue #745).
		 * @since 2.0.2 The persist-and-announce tail moved into {@see self::commit_values()},
		 *              shared with the Store API path (#964).
		 *
		 * @since 2.1.9 What is persisted follows the order's own shipping line when it has one, not
		 *              the posted `shipping_method[0]` (#1817); validation still reads the post.
		 *
		 * @param array<string, mixed> $posted raw posted data (e.g. `$_POST`)
		 * @param \WC_Order|int        $order  order object or id to save onto
		 *
		 * @return bool true when the data was valid and saved; false when checkout is blocked
		 */
		public function process( array $posted, $order ): bool {
			$values = $this->sanitize_posted_data( $posted );
			$state  = [
				'chosen_shipping_method' => self::normalize_method_id( wc_clean( (string) wp_unslash( $posted['shipping_method'][0] ?? '' ) ) ),
				'country'                => wc_clean( (string) wp_unslash( $posted['billing_country'] ?? '' ) ),
			];

			if ( ! $this->validate( $values, $state ) ) {
				return false;
			}

			// Validation above ran on what the buyer submitted; WHAT TO PERSIST follows the order's own
			// shipping line — the source the pickup handler reads too (#1817).
			$this->commit_values( $order, $values, self::order_chosen_method( $order, $state['chosen_shipping_method'] ) );

			return true;
		}

		/**
		 * The bare id of the method an already-created order was placed with.
		 *
		 * The order's first shipping line wins over `$posted_method`: it is what the order really carries and
		 * what the pickup handler decides on, while the submit's `shipping_method[0]` can be empty or rewritten
		 * by a third-party plugin, which used to drop the pickup field while the pickup data was still saved
		 * (#1817). A multi-package order is read the same way as everywhere else — package 0, the first line.
		 * An order without a shipping line (or an order id, which is not loaded here) keeps the posted value.
		 *
		 * @since 2.1.9
		 *
		 * @param \WC_Order|int $order         the created order (an id keeps the posted value)
		 * @param string        $posted_method the bare id the submit carried, or an empty string
		 *
		 * @return string bare method id (no `:instance_id`)
		 */
		private static function order_chosen_method( $order, string $posted_method ): string {
			if ( ! $order instanceof \WC_Order ) {
				return $posted_method;
			}

			$from_order = self::store_api_chosen_method( $order );

			return '' !== $from_order ? $from_order : $posted_method;
		}

		/**
		 * The persist-and-announce tail every checkout path shares: drop the stale pickup
		 * values, save what is left (with the per-field and `checkout_data_saved` hooks) and
		 * fire `checkout_processed`.
		 *
		 * Takes ALREADY-VALIDATED, clean values. The classic checkout reaches it through
		 * {@see self::process()} after `validate()` passed; the block checkout (Store API)
		 * reaches it through {@see self::handle_store_api_order_processed()} with values
		 * derived from the order and the session, which no customer typed into a form and
		 * which therefore skip form validation (nothing in the block form can supply a
		 * custom field, so validating them would only ever lose the order's data).
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order|int        $order                  order object or id to save onto
		 * @param array<string, mixed> $values                 clean values keyed by field id
		 * @param string               $chosen_shipping_method the chosen method (bare, or `id:instance_id`)
		 *
		 * @return void
		 */
		protected function commit_values( $order, array $values, string $chosen_shipping_method ): void {
			$persisted_values = $this->drop_stale_pickup_values( $values, $chosen_shipping_method );

			$this->save( $order, $persisted_values, $chosen_shipping_method );
			$this->remember_checkout_location( $order, $chosen_shipping_method );

			/**
			 * Fires after posted checkout data is sanitized, validated and saved.
			 *
			 * @since 1.5.0
			 *
			 * @param \WC_Order|int        $order  the order saved onto
			 * @param array<string, mixed> $values the saved values keyed by field id
			 */
			do_action( $this->hook( 'checkout_processed' ), $order, $persisted_values );
		}

		/**
		 * Stores the selected settlement on framework shipping orders for the admin editor.
		 *
		 * The order's city and country gate the customer record, so stale locality state can
		 * never be attached to a different delivery address. The opaque provider payload is
		 * dropped: rates and adapters need the normalized Location_Record contract, and order
		 * meta must not retain provider secrets or unrelated raw response fields.
		 *
		 * @since 2.0.2
		 * @param \WC_Order|int $order The order being placed.
		 * @param string        $chosen_shipping_method Chosen method id, with optional instance.
		 * @return void
		 */
		protected function remember_checkout_location( $order, string $chosen_shipping_method ): void {
			if ( ! $order instanceof \WC_Order ) {
				return;
			}

			$method_id = self::normalize_method_id( $chosen_shipping_method );

			if ( ! $this->is_framework_shipping_method( $method_id ) ) {
				return;
			}

			$shipping_city    = trim( (string) $order->get_shipping_city() );
			$shipping_country = strtoupper( (string) $order->get_shipping_country() );

			if ( '' === $shipping_city ) {
				$shipping_city    = trim( (string) $order->get_billing_city() );
				$shipping_country = strtoupper( (string) $order->get_billing_country() );
			}

			if ( '' === $shipping_city || '' === $shipping_country || ! $this->location_service()->is_active() ) {
				return;
			}

			$record = $this->location_service()->get_customer_record_at( 'settlement', $shipping_country );

			if ( null === $record || ! self::record_names_city( $record, $shipping_city ) ) {
				return;
			}

			$data        = $record->to_array();
			$data['raw'] = null;

			\Woodev_Order_Compatibility::update_order_meta( $order, self::ORDER_LOCATION_META_KEY, $data );
		}

		/**
		 * Whether a bare method id resolves to a framework shipping method.
		 *
		 * @since 2.0.2
		 * @param string $method_id Bare shipping method id.
		 * @return bool
		 */
		protected function is_framework_shipping_method( string $method_id ): bool {
			return null !== self::resolve_chosen_shipping_method_instance( $method_id );
		}

		/**
		 * Whether a settlement record names the order's saved city — its own locality or, for a
		 * nested record, its parent ({@see \Woodev\Framework\Shipping\Location\Location_Record::names_locality()}),
		 * so an order placed with City «Черкизово» keeps its location meta.
		 *
		 * @since 2.0.2
		 * @since 2.0.26 Accepts a nested settlement's own name.
		 * @param \Woodev\Framework\Shipping\Location\Location_Record $record The settlement record.
		 * @param string                                              $city The order's delivery city.
		 * @return bool
		 */
		private static function record_names_city( \Woodev\Framework\Shipping\Location\Location_Record $record, string $city ): bool {
			if ( \Woodev\Framework\Shipping\Location\Location_Record::LEVEL_SETTLEMENT !== $record->level() ) {
				return false;
			}

			return $record->names_locality( $city );
		}

		/**
		 * Builds a namespaced forward-hook name.
		 *
		 * @since 1.5.0
		 *
		 * @param string $name bare hook suffix
		 *
		 * @return string the full hook name, e.g. `woodev_shipping_{prefix}_{name}`
		 */
		private function hook( string $name ): string {
			$prefix = '' !== $this->hook_prefix ? $this->hook_prefix . '_' : '';

			return 'woodev_shipping_' . $prefix . $name;
		}

		/**
		 * Adds a WooCommerce error notice when one is available.
		 *
		 * @since 1.5.0
		 *
		 * @param string $message the error message
		 *
		 * @return void
		 */
		private function add_error( string $message ): void {
			if ( function_exists( 'wc_add_notice' ) ) {
				wc_add_notice( $message, 'error' );
			}
		}

		/**
		 * Determines whether a value counts as blank for validation.
		 *
		 * Strings are blank when they trim to empty; everything else is blank only when
		 * `null` or an empty array. A literal `'0'` is therefore NOT blank.
		 *
		 * @since 1.5.0
		 *
		 * @param mixed $value the value to test
		 *
		 * @return bool
		 */
		private static function is_blank( $value ): bool {
			if ( is_string( $value ) ) {
				return '' === trim( $value );
			}

			return null === $value || [] === $value;
		}

		/**
		 * Resolves the label to use in a generated checkout error message for a descriptor.
		 *
		 * Falls back from the dedicated `error_label` — a messages-only label independent
		 * of the visual `label`, see {@see Field::set_error_label()} — to the visual
		 * `label`, and only as a last resort to the raw field `id`. A field whose visible
		 * control is not its own native input (e.g. a hidden pickup-point field driven by
		 * a "Choose pickup point" button) legitimately has an empty visual `label`; falling
		 * straight to `id` there is what showed the buyer a raw field key (#299, #134).
		 *
		 * @since 2.0.2
		 *
		 * @param array<string, mixed> $field normalized field descriptor
		 *
		 * @return string
		 */
		private static function message_label( array $field ): string {
			$error_label = (string) ( $field['error_label'] ?? '' );

			if ( '' !== $error_label ) {
				return $error_label;
			}

			$label = (string) ( $field['label'] ?? '' );

			if ( '' !== $label ) {
				return $label;
			}

			return ! empty( $field['is_pickup_slot'] )
				? __( 'Pickup point', 'woodev-plugin-framework' )
				: (string) $field['id'];
		}

		/**
		 * Builds the "you must supply this" error message for a descriptor.
		 *
		 * Three cases, in order:
		 *
		 * 1. The plugin supplied the whole sentence ({@see Field::set_required_message()})
		 *    — used verbatim. The framework's own nouns are carrier-neutral by default
		 *    and a carrier's may not be (Почта РФ has отделения, not пункты выдачи).
		 * 2. The field's visible control is a BUTTON, not its own input
		 *    (`is_pickup_slot`) — «Вы не выбрали пункт выдачи заказов.». Such a field
		 *    has no value to specify and, since #274/#323, not even a visible caption:
		 *    a message telling the buyer to fill in a field sends them looking for an
		 *    input that is not on the page (#327, found on the rig).
		 * 3. Anything else — the generic «Укажите значение поля «%s».», which is
		 *    accurate for a field the customer really does type into.
		 *
		 * #299 had tried to serve cases 2 and 3 with ONE template, widening the verb
		 * from "Заполните" to "Укажите". That was not enough: the rest of the sentence
		 * («значение поля») still describes an input, which is what #327 reported.
		 *
		 * @since 1.5.0
		 * @since 2.0.2 Label resolution delegated to {@see message_label()} (adds `error_label`).
		 * @since 2.0.2 Wording changed from "Заполните" to "Укажите" so the shared template
		 *              also fits button-driven fields, not just typed inputs (#299).
		 * @since 2.0.2 Button-driven fields get their own message instead of the shared
		 *              template, and a plugin can replace it wholesale (#327).
		 *
		 * @param array<string, mixed> $field normalized field descriptor
		 *
		 * @return string
		 */
		private static function required_message( array $field ): string {
			$supplied = self::supplied_required_message( $field );

			if ( '' !== $supplied ) {
				return $supplied;
			}

			if ( ! empty( $field['is_pickup_slot'] ) ) {
				return __( 'You have not chosen a pickup point.', 'woodev-plugin-framework' );
			}

			/* translators: %s: checkout field label */
			return sprintf( __( 'Please fill in the “%s” field.', 'woodev-plugin-framework' ), self::message_label( $field ) );
		}

		/**
		 * The plugin-supplied whole-message override for a descriptor, or `''`.
		 *
		 * Read by both paths that can report a missing pickup point — the per-field
		 * required loop (through {@see required_message()}) and the independent
		 * backstop in {@see validate()} — because the override is a statement about the
		 * FIELD, not about whichever code path happened to catch it (#327).
		 *
		 * @since 2.0.2
		 *
		 * @param array<string, mixed> $field normalized field descriptor
		 *
		 * @return string
		 */
		private static function supplied_required_message( array $field ): string {
			return (string) ( $field['required_message'] ?? '' );
		}

		/**
		 * Builds the "invalid value" error message for a descriptor: the plugin's own whole
		 * sentence ({@see Field::set_invalid_message()}) when it supplied one, the
		 * framework's template otherwise.
		 *
		 * The override exists because this message has the SAME defect its sibling had
		 * (#327, fixed there; #328 for this one): for a field whose visible control is a
		 * BUTTON, «Поле «Пункт выдачи» заполнено некорректно.» sends the customer looking
		 * for an input that is not on the page. The framework deliberately ships NO
		 * button-specific default of its own here, and that asymmetry with
		 * {@see self::required_message()} is the decision, not an omission: "you did not
		 * choose a point" is a fact the framework knows, while for an already-chosen point
		 * "filled in incorrectly" most likely means "that point is unavailable" — a
		 * different statement only the domain can vouch for. So the framework owns when the
		 * message appears and the plugin owns the words (#328's own recommendation).
		 *
		 * Only reachable through a plugin's {@see Field::set_validate_callback()} returning
		 * a bare `false`: a callback returning a `WP_Error` supplies its own message, which
		 * {@see self::validate()} uses instead of ever calling this.
		 *
		 * @since 1.5.0
		 * @since 2.0.2 Label resolution delegated to {@see message_label()} (adds `error_label`).
		 * @since 2.0.2 A plugin can replace the whole sentence (#328).
		 *
		 * @param array<string, mixed> $field normalized field descriptor
		 *
		 * @return string
		 */
		private static function invalid_message( array $field ): string {
			$supplied = (string) ( $field['invalid_message'] ?? '' );

			if ( '' !== $supplied ) {
				return $supplied;
			}

			/* translators: %s: checkout field label */
			return sprintf( __( 'The “%s” field is filled in incorrectly.', 'woodev-plugin-framework' ), self::message_label( $field ) );
		}

		/**
		 * Returns the chosen shipping method for the first package from the posted data.
		 *
		 * WooCommerce posts `shipping_method` as a zero-indexed array keyed by package index;
		 * we take index 0 as the primary method. WooCommerce verifies the checkout nonce
		 * before its checkout hooks fire, so no separate nonce check is performed here.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Delegates to {@see self::resolve_chosen_method_id_from_post()} so
		 *              {@see self::apply_gateway_coordination()} — `public static`, no `$this`
		 *              — can reuse the exact same `$_POST` read (issue #713).
		 *
		 * @return string bare method id (the `:instance_id` suffix is stripped), or empty string
		 */
		private function chosen_shipping_method(): string {
			return self::resolve_chosen_method_id_from_post();
		}

		/**
		 * The bare id of the method a classic checkout submit places the first package with.
		 *
		 * The session's choice, as WooCommerce builds the order's shipping line from it: final once
		 * `update_session()` has taken the posted address and method and recalculated the rates, so
		 * from `woocommerce_after_checkout_validation` on. A post that names no method, or one
		 * WooCommerce did not accept, never outweighs it (#1825).
		 *
		 * Only for a classic submit: its hooks, and gateway coordination while it places the order
		 * ({@see self::coordinated_method_id()}). A page render or the pay-for-order screen has no
		 * submit the session could stand in for. Without a session the post is all there is.
		 *
		 * @internal
		 *
		 * @since 2.1.38
		 *
		 * @return string bare method id (no `:instance_id`), or empty string
		 */
		public static function placed_method_id(): string {
			$session = function_exists( 'WC' ) ? ( WC()->session ?? null ) : null;

			// A cart with nothing to ship gets no shipping line, whatever the session still holds.
			if ( ! $session || ! Checkout_Config::cart_needs_shipping() ) {
				return self::resolve_chosen_method_id_from_post();
			}

			$chosen = (array) $session->get( 'chosen_shipping_methods' );
			$method = $chosen[0] ?? '';

			return is_string( $method ) ? self::normalize_method_id( $method ) : '';
		}

		/**
		 * Reads and normalizes the chosen shipping method from `$_POST`, statically.
		 *
		 * The `$_POST` read itself, factored out of {@see self::chosen_shipping_method()} so
		 * a static caller with no `$this` — {@see self::coordinated_method_id()} — reads
		 * the exact same source rather than a second, potentially-drifting copy. WooCommerce
		 * verifies the checkout nonce before its checkout hooks fire, so no separate nonce
		 * check is performed here.
		 *
		 * @since 2.0.2
		 *
		 * @return string bare method id (the `:instance_id` suffix is stripped), or empty string
		 */
		private static function resolve_chosen_method_id_from_post(): string {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce before its checkout hooks fire; values are cleaned in sanitize_posted_data().
			$method = wc_clean( (string) wp_unslash( $_POST['shipping_method'][0] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated

			return self::normalize_method_id( (string) $method );
		}

		/**
		 * The bare id of the method payment-gateway coordination answers for.
		 *
		 * While a classic submit places the order it is the method the order gets
		 * ({@see self::placed_method_id()}, #2147). Everywhere else — a page render,
		 * `update_order_review`, the pay-for-order screen — only the post speaks.
		 *
		 * @since 2.1.38
		 *
		 * @return string bare method id (no `:instance_id`), or empty string
		 */
		private static function coordinated_method_id(): string {
			return self::is_placing_classic_order()
				? self::placed_method_id()
				: self::resolve_chosen_method_id_from_post();
		}

		/**
		 * Whether this request is a classic checkout submit that is past `woocommerce_checkout_process`.
		 *
		 * WooCommerce evaluates the gateways for the order only after `update_session()` has taken
		 * the post. While that action still runs, the session holds the previous choice.
		 *
		 * @since 2.1.38
		 *
		 * @return bool
		 */
		private static function is_placing_classic_order(): bool {
			return did_action( 'woocommerce_checkout_process' ) && ! doing_action( 'woocommerce_checkout_process' );
		}

		/**
		 * Resolves the `\Woodev\Framework\Shipping\Shipping_Method` instance for a bare
		 * shipping method id.
		 *
		 * Mirrors {@see Checkout_Config::pickup_method_ids()}'s own established idiom for
		 * exactly this indirection: `WC()->shipping()->get_shipping_methods()`
		 * (`WC_Shipping::get_shipping_methods()`) returns one instance per REGISTERED method
		 * id — a default instance, not the customer's per-zone one — which is enough here
		 * because a `supports_*()` predicate reflects a capability the method CLASS declares
		 * (typically in its own constructor via {@see \Woodev\Framework\Shipping\Shipping_Method::add_support()}),
		 * not a per-zone instance setting.
		 *
		 * Guarded exactly like {@see Checkout_Config::pickup_method_ids()}, for the same
		 * reason (see that method's own docblock): `WC()->shipping()` is never gated by
		 * `is_request( 'frontend' )`, so this only ever degrades when WooCommerce itself is
		 * not loaded (e.g. the unit suite).
		 *
		 * @since 2.0.2
		 *
		 * @param string $bare_id bare method id (no `:instance_id` suffix)
		 *
		 * @return \Woodev\Framework\Shipping\Shipping_Method|null
		 */
		private static function resolve_chosen_shipping_method_instance( string $bare_id ): ?\Woodev\Framework\Shipping\Shipping_Method {
			if ( '' === $bare_id || ! function_exists( 'WC' ) || ! method_exists( WC(), 'shipping' ) || ! WC()->shipping() ) {
				return null;
			}

			foreach ( WC()->shipping()->get_shipping_methods() as $method ) {
				if ( $method instanceof \Woodev\Framework\Shipping\Shipping_Method && $method->get_id() === $bare_id ) {
					return $method;
				}
			}

			return null;
		}

		/**
		 * Resolves THIS instance's own posted pickup-point value for the chosen method, or
		 * `null`.
		 *
		 * Reuses {@see self::pickup_slot_fields()} (this plugin's own pickup-slot field
		 * descriptors) and {@see Checkout_Config::resolve_required()} (resolves the
		 * `is_pickup_method` condition-spec sentinel the exact same way
		 * {@see self::stale_pickup_field_ids()} already does) to find the one field, if any,
		 * whose `required` condition names the chosen method — then reads that field's OWN
		 * posted value. A plugin whose pickup-slot field does not require the chosen method
		 * (because the customer picked a DIFFERENT method, possibly another plugin's)
		 * correctly returns `null` here rather than a stale leftover value — the same reason
		 * {@see self::drop_stale_pickup_values()} exists.
		 *
		 * @since 2.0.2
		 *
		 * @param \Woodev\Framework\Shipping\Shipping_Method|null $chosen_method the resolved chosen method, or `null`
		 *
		 * @return string|null
		 */
		private function resolve_own_pickup_point( ?\Woodev\Framework\Shipping\Shipping_Method $chosen_method ): ?string {
			if ( null === $chosen_method || ! $chosen_method->is_pickup_shipping() ) {
				return null;
			}

			$chosen_id = $chosen_method->get_id();

			foreach ( $this->pickup_slot_fields() as $field ) {
				$resolved = Checkout_Config::resolve_required( $field['required'] ?? false );

				if ( ! is_array( $resolved ) || 'in' !== ( $resolved['operator'] ?? '' ) || ! is_array( $resolved['value'] ?? null ) ) {
					continue;
				}

				if ( ! self::chosen_method_matches( $chosen_id, $resolved['value'] ) ) {
					continue;
				}

				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce before its checkout hooks fire.
				$value = wc_clean( (string) wp_unslash( $_POST[ (string) $field['id'] ] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated

				if ( '' !== $value ) {
					return $value;
				}
			}

			return null;
		}

		/**
		 * Coordinates payment-gateway availability with the customer's chosen shipping
		 * method and (when applicable) chosen pickup point (issue #713).
		 *
		 * WHY `woocommerce_available_payment_gateways`. It is WooCommerce's OWN seam for
		 * exactly this question (`WC_Payment_Gateways::get_available_payment_gateways()`) —
		 * already fired on checkout page load, on every `update_order_review` AJAX request
		 * (which posts the full checkout form, `shipping_method` included, whenever the
		 * customer changes shipping method or pickup point), and again at order submission.
		 * Hooking it here means every one of those evaluations re-derives the chosen method
		 * fresh (via {@see self::coordinated_method_id()} — never cached across calls), so it
		 * always answers for the customer's CURRENT choice.
		 *
		 * WHY THIS FIRES EXACTLY ONCE, NOT ONCE PER INSTALLED PLUGIN. Several carrier
		 * plugins may each build their own `Checkout_Handler` and each call
		 * {@see self::register()} — see that method's own docblock for why a
		 * `[ self::class, __FUNCTION__ ]` callback (no `$this`) is exactly what makes
		 * WordPress collapse every plugin's registration into ONE stored callback. A
		 * `[ $this, ... ]` callback per plugin — the shape every OTHER hook in `register()`
		 * uses — would instead fire N times for N plugins during a SINGLE WooCommerce
		 * evaluation, each carrying a redundant, per-instance-inconsistent copy of the SAME
		 * logical decision. That is the exact shape of the fleet-vs-plugin bug class already
		 * caught three times in this codebase (#736, #746, #749) — see gotcha
		 * `a-process-static-once-per-request-gate-checks-only-the-first-plugin.md`.
		 *
		 * WHY THE PICKUP POINT NEEDS {@see self::$instances} AT ALL. A pickup-slot field id
		 * is plugin-supplied and opaque to the framework — only the plugin whose OWN
		 * `Checkout_Handler` declared it can recognize it, and this callback, being static,
		 * has no `$this` of its own. Iterating the small per-request instance list and asking
		 * each one for {@see self::resolve_own_pickup_point()} is the only way this static
		 * callback can still answer that question without hardcoding any plugin's field id.
		 *
		 * @since 2.0.2
		 * @since 2.1.44 Removes payment on receipt for a framework delivery in a foreign currency
		 *              ({@see Foreign_Currency_Payments}).
		 *
		 * @param mixed $available_gateways the available payment gateways WooCommerce resolved so far
		 *
		 * @return array<string, \WC_Payment_Gateway>
		 */
		public static function apply_gateway_coordination( $available_gateways ): array {
			$available_gateways = is_array( $available_gateways ) ? $available_gateways : [];

			$chosen_method = self::resolve_chosen_shipping_method_instance( self::coordinated_method_id() );
			$pickup_point  = null;

			foreach ( self::$instances as $instance ) {
				$pickup_point = $instance->resolve_own_pickup_point( $chosen_method );

				if ( null !== $pickup_point ) {
					break;
				}
			}

			/**
			 * Filters the available payment gateways for the customer's chosen shipping
			 * method and (when applicable) chosen pickup point.
			 *
			 * Formalizes, as a framework contract, a decision carrier plugins previously had
			 * to make by hand — e.g. a pickup carrier unsetting its own COD gateway when the
			 * chosen pickup point does not accept cash (issue #713). The framework makes NO
			 * such decision for them: neither
			 * {@see \Woodev\Framework\Shipping\Shipping_Method::supports_cod()} (nor the other
			 * two capability predicates) being `false`, nor `$chosen_method` or
			 * `$pickup_point` being `null`, removes anything here by itself. A consumer that
			 * wants that behaviour implements it in this filter. The one removal of the
			 * framework's own comes after the filter: payment on receipt in a foreign
			 * currency ({@see Foreign_Currency_Payments}).
			 *
			 * @since 2.0.2
			 *
			 * @param array<string, \WC_Payment_Gateway> $available_gateways the available payment gateways, keyed by gateway id
			 * @param \Woodev\Framework\Shipping\Shipping_Method|null $chosen_method the customer's chosen shipping method instance, or `null`
			 *        when none is chosen yet (e.g. first checkout page load) or it could not be resolved
			 * @param string|null $pickup_point the posted pickup-point value for the chosen method, or `null` when the
			 *        chosen method is not a pickup method, or no point has been chosen yet
			 *
			 * @return array<string, \WC_Payment_Gateway>
			 */
			$available_gateways = apply_filters( 'woodev_shipping_available_payment_gateways', $available_gateways, $chosen_method, $pickup_point );

			// After the filter, so a consumer cannot offer what the export would refuse (#2238).
			$available_gateways = Foreign_Currency_Payments::filter( is_array( $available_gateways ) ? $available_gateways : [] );

			// the pay-for-order page of an order whose delivery is collected on receipt: only the gateways with the switch (#2299)
			return \Woodev\Framework\Shipping\Delivery_On_Receipt::narrow_gateways_for_order_to_pay( $available_gateways );
		}

		/**
		 * Strips the `:instance_id` suffix from a WooCommerce shipping-method value.
		 *
		 * WooCommerce posts the chosen method as `method_id:instance_id` whenever the zone has
		 * an instance id (the usual case). Condition-specs and the requires-pickup list are
		 * declared against the BARE method id, and the JS store's `setChosenMethod()` strips the
		 * suffix client-side — so every server entry point must normalise identically or the same
		 * spec evaluates differently depending on which path validated it.
		 *
		 * @since 2.0.2
		 *
		 * @param string $method Raw posted shipping-method value.
		 *
		 * @return string Bare method id, or empty string.
		 */
		private static function normalize_method_id( string $method ): string {
			return explode( ':', $method )[0];
		}

		/**
		 * Returns the billing country from the posted data.
		 *
		 * WooCommerce verifies the checkout nonce before its checkout hooks fire, so no
		 * separate nonce check is performed here.
		 *
		 * @since 2.0.2
		 *
		 * @return string sanitized ISO 2-letter country code, or empty string
		 */
		private function posted_country(): string {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce before its checkout hooks fire; values are cleaned in sanitize_posted_data().
			return wc_clean( (string) wp_unslash( $_POST['billing_country'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated
		}

		/**
		 * Returns the posted country of one address section.
		 *
		 * `location-cascade.js` scopes a shipping-section node to `#shipping_country` and
		 * every other node to `#billing_country`, never arbitrating one against the other,
		 * so the server must read the same field for the section it is judging. A blank
		 * shipping country is NOT replaced by billing's, for the same isolation reason; the
		 * location predicates treat blank as country-blind.
		 *
		 * @since 2.0.2
		 *
		 * @param string $section `billing` or `shipping`
		 *
		 * @return string sanitized ISO 2-letter country code, or empty string
		 */
		private function posted_country_for_section( string $section ): string {
			if ( 'shipping' !== $section ) {
				return $this->posted_country();
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce before its checkout hooks fire; values are cleaned in sanitize_posted_data().
			return wc_clean( (string) wp_unslash( $_POST['shipping_country'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated
		}

		/**
		 * Determines whether a field id belongs to the native WooCommerce address namespace.
		 *
		 * WooCommerce persists `billing_*` and `shipping_*` fields as core order properties
		 * via its own checkout pipeline. Writing them again as plugin order-meta would
		 * double-store the value and cause silent drift after order edits or refunds. This
		 * heuristic covers the two address namespaces that WC always owns; plugin-defined
		 * ids (e.g. `carrier_pickup_point`, `pvz_id`) never start with these prefixes.
		 *
		 * @since 2.0.2
		 *
		 * @param string $id field id to test
		 *
		 * @return bool true when WooCommerce already persists this field natively
		 */
		protected function is_native_wc_field( string $id ): bool {
			return 0 === strpos( $id, 'billing_' ) || 0 === strpos( $id, 'shipping_' );
		}

		/**
		 * The checkout section(s) a Location-Provider field's cascade attaches to (Rule
		 * 7b, `docs-internal/AGENT-RULES.md`): a store forcing shipping to the billing
		 * address (`woocommerce_ship_to_destination === 'billing_only'`) attaches ONLY to
		 * `billing` — WooCommerce drops the shipping fieldset from the checkout form
		 * entirely in that mode ({@see \WC_Checkout::maybe_skip_fieldset()}), so a field
		 * left on `shipping` alone would never render. Every other store configuration
		 * attaches to BOTH `billing` and `shipping` — not "whichever one determines
		 * delivery" — because WooCommerce still renders both fieldsets and lets the
		 * customer type two genuinely different addresses into them.
		 *
		 * Deliberately reads `wc_ship_to_billing_address_only()` rather than
		 * reimplementing its `'billing_only' === get_option( 'woocommerce_ship_to_destination' )`
		 * check — the same reasoning
		 * {@see \Woodev\Framework\Shipping\Pickup\Address_Target::resolve()} documents for
		 * its own, narrower question (WHERE to write one chosen address, versus this
		 * method's WHICH section(s) a field belongs to at all — do not derive this method
		 * from that one; see that class's own docblock for why the two never fully agree).
		 *
		 * @since 2.0.2
		 *
		 * @return string[] `[ 'billing' ]` or `[ 'billing', 'shipping' ]`.
		 */
		protected static function location_target_sections(): array {
			return wc_ship_to_billing_address_only() ? [ 'billing' ] : [ 'billing', 'shipping' ];
		}

		/**
		 * Derives a Location-Provider field's WooCommerce-convention suffix by stripping a
		 * leading `billing_`/`shipping_` prefix, or returns the id unchanged when neither
		 * prefix is present.
		 *
		 * Used to reconstruct the sibling id for the OTHER address section: `shipping_city`
		 * and a bare `city` both yield the same `city` suffix, so
		 * {@see self::location_field_variants()} builds the same `billing_city` /
		 * `shipping_city` pair regardless of which convention the host plugin declared the
		 * field id with.
		 *
		 * @since 2.0.2
		 *
		 * @param string $id field id as declared via {@see Field::source_location()}.
		 *
		 * @return string
		 */
		protected static function strip_address_prefix( string $id ): string {
			foreach ( [ 'billing_', 'shipping_' ] as $prefix ) {
				if ( 0 === strpos( $id, $prefix ) ) {
					return substr( $id, strlen( $prefix ) );
				}
			}

			return $id;
		}

		/**
		 * Expands one Location-Provider field descriptor into the WC-keyed variant(s) it
		 * actually attaches to ({@see self::location_target_sections()}), each carrying its
		 * own derived `id` and `section`. Every other descriptor key (`type`, `label`,
		 * `required`, callables, …) is carried through unchanged onto every variant.
		 *
		 * @since 2.0.2
		 *
		 * @param string               $id    the field's declared id.
		 * @param array<string, mixed> $field its normalized descriptor.
		 *
		 * @return array<string, array<string, mixed>> one or two descriptors keyed by their
		 *         derived id.
		 */
		protected static function location_field_variants( string $id, array $field ): array {
			$suffix   = self::strip_address_prefix( $id );
			$variants = [];

			foreach ( self::location_target_sections() as $section ) {
				$variant_id              = $section . '_' . $suffix;
				$variant                 = $field;
				$variant['id']           = $variant_id;
				$variant['section']      = $section;
				$variants[ $variant_id ] = $variant;
			}

			return $variants;
		}

		/**
		 * The managed field descriptors keyed by the id WooCommerce actually keys checkout
		 * data with.
		 *
		 * A Location-Provider field ({@see Field::source_location()}) is fanned across the
		 * section(s) Rule 7b attaches it to ({@see self::location_target_sections()});
		 * every other field passes through unchanged, keyed by its own declared id.
		 * {@see self::inject()}, {@see self::sanitize_posted_data()}, {@see self::validate()},
		 * {@see self::save()}, {@see self::handle_checkout_get_value()} and
		 * {@see self::guard_native_field_conflicts()} all key off this rather than
		 * {@see Checkout_Fields::get_fields()} directly, so WooCommerce's checkout array,
		 * posted-data handling and native-field bookkeeping agree on the SAME ids the
		 * browser actually submits.
		 *
		 * ID PRECEDENCE (issue #458 round 4). Two descriptors can claim the SAME id, and the
		 * ordinary case is not an author error at all: the §8 demo declares `billing_state`
		 * directly while a `source_location( 'region' )` field declared as `shipping_state`
		 * is fanned by Rule 7b into a `billing_state` variant too. The FRAMEWORK creates that
		 * collision — the plugin never asked for the second claim — so it is resolved by a
		 * documented rule and reported nowhere. It was briefly a `_doing_it_wrong()` (round 3);
		 * that was wrong twice over: the notice fired on a legitimate configuration, and
		 * `_doing_it_wrong()` states "the developer called this incorrectly", which nobody did.
		 * It also broke five integration tests, which is how the mistake surfaced.
		 *
		 * The rule, in order:
		 *
		 * 1. **A directly declared descriptor beats a Rule 7b fan-out variant**, whatever the
		 *    registration order. A direct declaration names that exact id on purpose; a
		 *    fan-out variant is derived by the framework, and deriving a claim must never
		 *    silently displace one an author actually wrote. This is also the behaviour that
		 *    shipped before round 3 (a direct descriptor won via unconditional assignment) —
		 *    it is now order-independent rather than incidental.
		 * 2. **Between two claims of the same kind, the FIRST registration wins**, matching
		 *    the order `Checkout_Fields::get_fields()` preserves and the tie-break precedent in
		 *    {@see \Woodev\Framework\Shipping\Location\Location_Provider_Registry::collect_all_provider_fields()}.
		 *    Two fan-out variants can only collide when two `source_location()` fields carry
		 *    the same address-prefix-stripped suffix (e.g. `billing_city` and `shipping_city`
		 *    both declared with `source_location()`), which Rule 7b makes redundant by
		 *    definition.
		 *
		 * The losing claim keeps the WINNER's position in the returned array, so the checkout
		 * field ORDER never depends on which descriptor won.
		 *
		 * KNOWN CONSEQUENCE, deliberately not worked around here: when a direct declaration
		 * takes the id the CURRENTLY ACTIVE address column would have used, the location
		 * cascade's only surviving variant is the other column's, so `location-cascade.js`
		 * puts the one live cascade there (Rule 7c). That is a configuration the plugin
		 * created by claiming one id twice, and the cure is to stop double-claiming it — not
		 * for the framework to overrule an explicit declaration.
		 *
		 * @since 2.0.2
		 *
		 * @return array<string, array<string, mixed>>
		 */
		protected function effective_fields(): array {
			$effective   = [];
			$declared_by = [];

			foreach ( $this->fields->get_fields() as $id => $field ) {
				$is_location = 'location' === ( $field['source_kind'] ?? null );
				$variants    = $is_location
					? self::location_field_variants( $id, $field )
					: [ $id => $field ];

				foreach ( $variants as $variant_id => $variant ) {
					// Rule 1: a fan-out variant never displaces an existing claim, and a direct
					// declaration never displaces another DIRECT one (rule 2, first wins).
					if ( isset( $effective[ $variant_id ] ) && ( $is_location || 'direct' === $declared_by[ $variant_id ] ) ) {
						continue;
					}

					// Assigning over an existing key keeps that key's original position, so a
					// direct declaration arriving after the fan-out variant it displaces
					// inherits its slot rather than moving to the end.
					$effective[ $variant_id ]   = $variant;
					$declared_by[ $variant_id ] = $is_location ? 'fan-out' : 'direct';
				}
			}

			return $effective;
		}

		/**
		 * {@see self::effective_fields()} for the cart being checked out: without the Location-Provider
		 * fields when the cart has nothing to ship (issue #1664).
		 *
		 * A cart of virtual products has no delivery address, so the site's own city/street setup stands:
		 * the framework neither injects, validates nor publishes to the browser (`location-cascade.js`
		 * would lock the street, `checkout-field-classic.js` would block «Оформить заказ») a field
		 * the cart does not need. Only the CHECKOUT-time callers use this; reads of saved orders
		 * keep {@see self::effective_fields()}.
		 *
		 * @since 2.0.28
		 *
		 * @return array<string, array<string, mixed>>
		 */
		protected function cart_effective_fields(): array {
			$fields = $this->effective_fields();

			if ( Checkout_Config::cart_needs_shipping() ) {
				return $fields;
			}

			return array_filter(
				$fields,
				static function ( array $field ): bool {
					return 'location' !== ( $field['source_kind'] ?? null );
				}
			);
		}

		/**
		 * Persists a single field value onto the order via HPOS-safe meta storage.
		 *
		 * Extracted as a protected seam so subclasses (and unit-test spies) can intercept
		 * persistence without depending on {@see \Woodev_Order_Compatibility} in test contexts.
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order|int $order order object or id to persist onto
		 * @param string        $id    field id used as the order-meta key
		 * @param mixed         $value the value to persist
		 *
		 * @return void
		 */
		protected function persist_field( $order, string $id, $value ): void {
			\Woodev_Order_Compatibility::update_order_meta( $order, $id, $value );
		}
	}

endif;
