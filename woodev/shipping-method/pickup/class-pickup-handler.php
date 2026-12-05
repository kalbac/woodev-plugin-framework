<?php
/**
 * Woodev Pickup Handler
 *
 * The framework's thin coordination point for the checkout pickup-point picker (SP-5
 * "pickup points + map" plan, Task 8). It hands the browser a JS-safe config (see
 * {@see self::get_js_config()}), enqueues the picker's frontend assets, registers the
 * `woodev/v1` pickup-points REST routes, and runs the server-side authority behind the
 * client's UX-only verdict: a re-check of the chosen point's constraints on
 * `woocommerce_after_checkout_validation`, plus — when the owning plugin wires it, see
 * {@see self::__construct()} — persistence of the full normalized point alongside the id
 * §8 already saves.
 *
 * Two deliberate deviations from the SP-5 plan text, both load-bearing:
 *
 * 1. **The constructor takes a {@see Point_Source}, not a bare strategy string.** The
 *    plan's signature was `( $plugin_id, $field_id, $strategy, $provider )`. A separately
 *    passed strategy can silently disagree with what the source actually declares via
 *    {@see Point_Source::get_strategy()} — and
 *    {@see \Woodev\Framework\Shipping\Rest_Api\Pickup_Controller} now ENFORCES the
 *    source's own declaration, refusing any query that does not match it. Advertising a
 *    different strategy to the browser than the one the REST layer enforces would make
 *    the client send queries the controller silently empties — a blank map with no error.
 *    `strategy` in {@see self::get_js_config()} is therefore always
 *    `$source->get_strategy()`, never a constructor argument.
 * 2. **`replaceAddress` carries `billingOnly`, never a resolved `target`.** The plan had
 *    this emit `[ 'enabled' => bool, 'target' => Address_Target::resolve( … ) ]` — a
 *    target baked in at PHP render time. `ship_to_different_address` is a LIVE checkbox
 *    the customer can tick after the page renders; a target resolved before that goes
 *    stale, and the mount would write the pickup address into `billing_*` while the real
 *    delivery fieldset (`shipping_*`) stays untouched — silently overwriting a genuinely
 *    separate billing address, exactly what
 *    {@see \Woodev\Framework\Shipping\Pickup\Address_Target}'s own docblock exists to
 *    prevent. Only the STABLE half — `wc_ship_to_billing_address_only()`, a store setting
 *    that cannot change mid-page — is emitted; the browser re-applies
 *    {@see \Woodev\Framework\Shipping\Pickup\Address_Target::resolve()}'s rule against the
 *    live checkbox at write time.
 *
 * `replaceAddress.enabled` follows the store's own `pickup_replace_address` setting
 * (Task 8, issue #362, design S7 — one of three pickup map behaviours a customer sees
 * across every carrier at once, so the STORE decides it, never a carrier plugin; see
 * {@see \Woodev\Framework\Shipping\Pickup\Pickup_Map_Settings}). `mapConfig` comes straight from the
 * active {@see \Woodev\Framework\Shipping\Map\Map_Provider}'s own
 * {@see \Woodev\Framework\Shipping\Map\Map_Provider::get_js_config()} (SP-5 Task 9) — this
 * handler owns none of that shape itself, only passes through a request-scoped `$context`.
 * {@see self::get_settings_fields()} (SP-5 Task 16) applies the same pass-through discipline to
 * the active provider's own {@see \Woodev\Framework\Shipping\Map\Map_Provider::get_settings_fields()}
 * — the handler never learns what a map key IS, only that the active provider may want one.
 *
 * The client verdict rendered in the modal is UX only. `woocommerce_after_checkout_validation`
 * hooks {@see self::handle_checkout_process()}, the real authority: it re-fetches the
 * chosen point via {@see Point_Source::fetch_details()} (the order only ever carries the
 * point id — the §8 field value) and re-runs {@see Constraint_Checker} against the live
 * cart weight and chosen payment method. A `null` result is an AUTHORITATIVE negative —
 * the carrier itself does not know this point — and blocks. Any THROWN exception — a
 * carrier {@see \Woodev_API_Exception}, but just as importantly a `\TypeError`, a
 * transport-library exception, or the plugin's own exception type, since
 * {@see Point_Source::fetch_details()} is a plugin seam wrapping a live carrier SDK — is a
 * failure mode entirely distinct from the identity gate §8 already guarantees: an uncaught
 * throw here is a FATAL on the checkout POST, not a validation notice, so every one of
 * them is caught (`\Throwable`, not a single exception class) and, by default, ALLOWS the
 * order through rather than converting a transient carrier hiccup or a plugin bug into a
 * lost order over a refinement check (COD + weight). This is filterable via
 * `woodev_shipping_pickup_recheck_outage_allows_checkout` for a merchant who would rather
 * block and resolve questionable points by hand; see {@see self::log_carrier_failure()}
 * for how the log line still tells a genuine carrier outage apart from an unexpected error.
 *
 * This class deliberately does NOT re-implement "a pickup point is required" —
 * {@see \Woodev\Framework\Shipping\Checkout\Checkout_Handler} already enforces that twice
 * over (a conditional-required field spec, plus an independent `requires_pickup` backstop
 * keyed by shipping-method id). A third gate here would either double the customer-visible
 * error or silently diverge from it, so a blank posted field value is simply not this
 * handler's concern.
 *
 * @since 2.0.2
 */

namespace Woodev\Framework\Shipping\Pickup;

use Woodev\Framework\Shipping\Checkout\Checkout_Handler;
use Woodev\Framework\Shipping\Location\{Location_Provider_Registry, Location_Record, Location_Service};
use Woodev\Framework\Shipping\Map\Map_Provider;
use Woodev\Framework\Shipping\Order\Shipping_Order_Handler;
use Woodev\Framework\Shipping\Rest_Api\Pickup_Controller;
use Woodev\Framework\Shipping\Settings\Shipping_Settings_Tab;
use Woodev\Framework\Shipping\Shipping_Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
} // Exit if accessed directly

if ( ! class_exists( '\\Woodev\\Framework\\Shipping\\Pickup\\Pickup_Handler' ) ) :

	/**
	 * Orchestrates the pickup-point picker: JS config, asset enqueueing, the server-side
	 * constraint re-check, and full-point persistence.
	 *
	 * @since 2.0.2
	 */
	class Pickup_Handler {
		/**
		 * Plugin identifier used to build the REST route and the JS config global name.
		 *
		 * @since 2.0.2
		 * @var string
		 */
		private string $plugin_id;

		/**
		 * The §8 checkout field id holding the chosen point code — the SAME id §8's
		 * Checkout_Handler already uses as the order-meta key for the point id.
		 *
		 * @since 2.0.2
		 * @var string
		 */
		private string $field_id;

		/**
		 * The plugin's carrier pickup-point source.
		 *
		 * @since 2.0.2
		 * @var Point_Source
		 */
		private Point_Source $source;

		/**
		 * The active map provider.
		 *
		 * Owns everything drawn inside the modal's map container; see
		 * {@see Map_Provider} for the seam. `get_js_config()` reads this provider's
		 * own {@see Map_Provider::get_id()} and
		 * {@see Map_Provider::get_js_config()} — never a bare id string —
		 * and {@see self::enqueue_assets()} enqueues under
		 * {@see Map_Provider::get_script_handle()} verbatim, so the `provider`
		 * config value and the enqueued HANDLE can never silently disagree with the
		 * provider. The enqueued script's FILE PATH is still built from
		 * {@see Map_Provider::get_id()} separately (`map-provider-{id}.js`) — that
		 * half is convention, not an enforced invariant; see
		 * {@see Map_Provider::get_script_handle()}'s own docblock.
		 *
		 * @since 2.0.2
		 * @var Map_Provider
		 */
		private Map_Provider $map_provider;

		/**
		 * The plugin's order-meta accessor, or null when the plugin has not wired
		 * full-point persistence.
		 *
		 * @since 2.0.2
		 * @var Shipping_Order_Handler|null
		 */
		private ?Shipping_Order_Handler $order_handler;

		/**
		 * The logical field name {@see Shipping_Order_Handler::store_pickup_point()} stores
		 * the full point under, or null when the plugin has not wired full-point
		 * persistence.
		 *
		 * ONE LOGICAL FIELD MEANS ONE POINT PER ORDER, AND THAT IS AN ACCEPTED LIMIT (issue
		 * #325, operator decision 16.08.2026): a multi-package cart is not built while
		 * nothing consumes it. This is the narrowest place where that shows, and the place
		 * a package dimension would be added — as a further entry in the plugin's own
		 * logical→real key map on {@see Shipping_Order_Handler}, which is already the only
		 * sanctioned destination for an installed-site order-meta key. Nothing else in the
		 * layer would have to move: the selection map is keyed (locality, type) and already
		 * holds many entries ({@see Pickup_Selection}), and the checkout backstop already
		 * enforces every declared slot rather than the first
		 * ({@see \Woodev\Framework\Shipping\Checkout\Checkout_Handler::pickup_slot_fields()}).
		 * Read this as a decision, not as an unfinished case.
		 *
		 * @since 2.0.2
		 * @var string|null
		 */
		private ?string $point_field_logical;

		/**
		 * Whether a confirmed selection triggers a WooCommerce checkout refresh.
		 *
		 * Default `false`. A refresh nobody asked for is a full `update_order_review` round
		 * trip — shipping recalculated, fragments re-rendered — paid on EVERY selection. A
		 * carrier whose price cannot change within a locality (CDEK: the rate is the
		 * locality's, not the point's) must never pay it; a carrier whose price DOES move
		 * with the point type (Yandex) opts in explicitly.
		 *
		 * Unlike `replaceAddress.enabled`/`selection.close` (Task 8, issue #362, design S7 —
		 * both now read from {@see Pickup_Map_Settings::current()}, a STORE setting, because
		 * a customer sees them across every carrier at once), whether a selection refreshes
		 * the checkout stays a CARRIER decision and keeps its own constructor argument: a
		 * refresh is a fact about how that carrier's price behaves, not a store preference.
		 *
		 * Travels to the browser as `selection.refreshCheckout`; same `??` reading rule
		 * {@see self::get_js_config()} documents for `selection.close`.
		 *
		 * @since 2.0.2
		 * @var bool
		 */
		private bool $refresh_checkout;

		/**
		 * Per-request memoization of {@see Point_Source::fetch_details()}, keyed by point
		 * id — see {@see self::fetch_point()}.
		 *
		 * @since 2.0.2
		 * @var array<string, Pickup_Point|null>
		 */
		private array $fetched_points = [];

		/**
		 * Per-request memoization of a thrown fetch failure, keyed by point id — a repeat
		 * lookup for the SAME id in the same request re-throws the same failure rather than
		 * hitting the carrier again.
		 *
		 * @since 2.0.2
		 * @var array<string, \Throwable>
		 */
		private array $fetch_failures = [];

		/**
		 * The plugin's hardcoded default viewport (Moscow for CDEK/Yandex.Delivery, etc.),
		 * used when the geocoder cascade cannot yet centre the map on the buyer's own city
		 * (spec D-7). REQUIRED — a shared, load-bearing value must never be something an
		 * author can forget, the same reasoning behind
		 * {@see \Woodev\Framework\Shipping\Map\Yandex_Map_Provider}'s required fallback
		 * key. Validated once, on construction, by {@see self::validate_default_location()}.
		 *
		 * @since 2.0.2
		 * @var array{center: array{0: float|int, 1: float|int}, zoom: int}
		 */
		private array $default_location;

		/**
		 * Plugin-supplied icon URLs, keyed by point type code, each holding up to a
		 * `default` and an `active` URL (spec D-5). Stored RAW — normalisation (dropping an
		 * unusable type, filling `active` from `default`, escaping every URL) happens once,
		 * at config-build time, in {@see self::normalized_point_icons()}, never here.
		 *
		 * @since 2.0.2
		 * @var array<string, array{default?: string, active?: string}>
		 */
		private array $point_icons;

		/**
		 * The two glyphs the framework itself ships for the sidebar list row and the point
		 * card's chip — never the map, which keeps drawing {@see self::$point_icons}/its own
		 * teardrop pins unchanged (issue #195, operator decision: a teardrop is a pointer at a
		 * coordinate, illegible once shrunk into a list row; the framework now owns a pair of
		 * square, transparent-background glyphs for exactly that surface). A carrier's type
		 * CODE (`PVZ`, `POSTAMAT`, ...) is arbitrary domain vocabulary the framework never
		 * sniffs — see {@see self::normalized_point_glyphs()} for why every type defaults to
		 * `warehouse` rather than a string heuristic over someone else's naming.
		 *
		 * @since 2.0.2
		 * @var string[]
		 */
		private const BUILTIN_GLYPHS = [ 'warehouse', 'package' ];

		/**
		 * The minimum zoom level {@see self::validate_default_location()} accepts,
		 * matching the map provider's own configured `minZoom` (spec D-7). A default
		 * viewport the map itself refuses to render at is not a usable obligation.
		 *
		 * @since 2.0.2
		 * @var int
		 */
		private const MIN_ZOOM = 8;

		/**
		 * The maximum zoom level {@see self::validate_default_location()} accepts,
		 * matching the map provider's own configured `maxZoom` (spec D-7).
		 *
		 * @since 2.0.2
		 * @var int
		 */
		private const MAX_ZOOM = 18;

		/**
		 * Framework fallback accent colour, used only when NEITHER the merchant setting
		 * NOR the plugin default survives sanitisation (spec D-15). The framework itself
		 * knows no carrier's brand — this exists purely so `resolve_accent_color()` always
		 * has a valid hex colour to fall back to.
		 *
		 * @since 2.0.2
		 * @var string
		 */
		private const DEFAULT_ACCENT_COLOR = '#06aedd';

		/**
		 * The WCAG contrast ratio the accent-FILL surface must clear against white text
		 * (issue #203) — `4.5:1`, the "normal text" threshold, not the `3:1` large-text
		 * allowance, because the smallest text drawn on the fill is a 10px counter badge.
		 *
		 * @since 2.0.2
		 * @var float
		 */
		private const FILL_TEXT_CONTRAST_MIN = 4.5;

		/**
		 * The darkening step {@see self::derive_accent_fill()} tries between 0% and
		 * {@see self::FILL_DARKEN_MAX_PERCENT} while white still fails
		 * {@see self::FILL_TEXT_CONTRAST_MIN} (issue #203).
		 *
		 * @since 2.0.2
		 * @var int
		 */
		private const FILL_DARKEN_STEP_PERCENT = 5;

		/**
		 * The darkening ceiling {@see self::derive_accent_fill()} gives up at, falling back
		 * to black on the UNDARKENED accent instead (issue #203). A colour that still fails
		 * white at 30% darkening is, by definition, light — black already reads excellently
		 * on a light colour, and darkening further would start destroying the brand colour
		 * itself (the issue's own example: `#ffeb3b` needs -50% for white, and the result is
		 * khaki, not yellow) for no readability gain over just using black. A sweep of
		 * 140,608 colours (issue #203) found zero colours where neither branch reaches
		 * {@see self::FILL_TEXT_CONTRAST_MIN} — this ceiling is not a compromise, every
		 * colour resolves one way or the other.
		 *
		 * @since 2.0.2
		 * @var int
		 */
		private const FILL_DARKEN_MAX_PERCENT = 30;

		/**
		 * The plugin's default accent colour (spec D-15) — drives the map's markers,
		 * outlines, focus ring and the active list item's own selection bar directly; the
		 * CTA, the drawer toggle, counter badges and the card chip draw on
		 * {@see self::resolve_accent_fill_color()}'s DERIVED fill instead, not this value
		 * raw (issue #203 split the brand colour from the filled-text surface). Overridden
		 * by {@see self::$setting_accent_color} when the merchant has set one.
		 *
		 * @since 2.0.2
		 * @var string
		 */
		private string $accent_color;

		/**
		 * The merchant's own accent-colour setting, or `''` when unset — resolution order
		 * is merchant setting → plugin default → framework default (spec D-15), the same
		 * shape as the API-key fallback.
		 *
		 * @since 2.0.2
		 * @var string
		 */
		private string $setting_accent_color;

		/**
		 * Whether the map offers an address search (Task 18, spec V-6), plugin-settable,
		 * default `true`. Deliberately a `Pickup_Handler` property, never a
		 * {@see Map_Provider} method: whether a carrier wants an address search is the
		 * plugin's decision, not the map library's, and `Map_Provider` currently declares
		 * only `get_id`/`get_label`/`get_script_handle`/`get_settings_fields`/
		 * `get_js_config`/`owns_chrome` — adding a seventh method would oblige both
		 * providers and every fixture to answer a question neither of them owns. Read by
		 * {@see self::get_js_config()}, which applies the
		 * `woodev_pickup_map_search_enabled` filter on top before emitting it.
		 *
		 * @since 2.0.2
		 * @var bool
		 */
		private bool $search_enabled;

		/**
		 * The plugin's pickup-selection scope, or null when the plugin has not wired
		 * selection persistence (issue #176). "No scope → no persistence" — the same
		 * discipline {@see self::$order_handler} already applies to full-point
		 * persistence: the framework must never coin a locality/type vocabulary or a
		 * session key of its own.
		 *
		 * @since 2.0.2
		 * @var Selection_Scope|null
		 */
		private ?Selection_Scope $selection_scope;

		/**
		 * The point id remembered in the session for the method a classic checkout POST chose,
		 * resolved once per request by {@see self::remembered_point_for_submitted_method()}; `null`
		 * until then (#1556).
		 *
		 * Cached because the session map is emptied by {@see self::forget_remembered_selections()}
		 * on `woocommerce_checkout_order_processed`, while another handler's callback on that same
		 * hook may still read the answer afterwards.
		 *
		 * @since 2.0.23
		 * @var string|null
		 */
		private ?string $checkout_fallback_point = null;

		/**
		 * The pickup point a SINGLE calculation is told to price for, as `[ method_id, point_id ]`, or
		 * `null` — set and cleared only by {@see self::with_request_selected_point()} (#1163).
		 *
		 * The admin order wizard has no WooCommerce session, so the session choice
		 * {@see self::get_selected_point_for_method()} reads is always empty there; this is the explicit,
		 * request-scoped stand-in. Never written into a session, never outlives the calculation.
		 *
		 * @since 2.0.7
		 * @var array{method_id: string, point_id: string}|null
		 */
		private ?array $request_point = null;

		/**
		 * Method ids for which {@see reconcile_pickup_scope()} has already reconciled
		 * a scope claim this request (issue #749), keyed by METHOD ID — never a bare
		 * process-wide bool.
		 *
		 * The check {@see reconcile_pickup_scope()} performs is per-method AND
		 * per-scope by its own nature (see that method's docblock): a single
		 * `Selection_Scope` instance only ever speaks for its own plugin's methods.
		 * A bare bool would let only the FIRST method checked in a request ever be
		 * reconciled, silently skipping every other method — and every other
		 * plugin's methods — for the rest of the request: the same defect issue #736
		 * fixed for
		 * {@see \Woodev\Framework\Shipping\Checkout\Checkout_Handler::$pickup_declarations_reconciled}
		 * and issue #746 fixed for {@see self::$location_context_wiring_reconciled}.
		 *
		 * @since 2.0.2
		 * @var array<string, true>
		 */
		private static array $pickup_scope_reconciled = [];

		/**
		 * The owning plugin, or null when the plugin has not wired the Location Provider
		 * layer (Task 15; issue #159). "No plugin → no location context" — the same
		 * discipline {@see self::$selection_scope} already applies: the framework never
		 * builds one of its own, only reads whatever `$plugin->get_location_service()`
		 * already resolves. Used to enrich the REST layer's {@see Point_Query} with the
		 * customer's current {@see Location_Record}/resolved carrier identity (see
		 * {@see self::location_context()}) and to expose the current locality KEY on the
		 * browser config (see {@see self::location_config_block()}) — independent of
		 * whatever {@see self::$selection_scope} implementation the plugin uses for
		 * point-selection persistence.
		 *
		 * @since 2.0.2
		 * @var Shipping_Plugin|null
		 */
		private ?Shipping_Plugin $plugin;

		/**
		 * Whether {@see self::reconcile_location_context_wiring()} has already reported a
		 * missing `$plugin` for a given plugin identity this request (issue #746), keyed
		 * by PLUGIN ID — never a bare process-wide bool.
		 *
		 * A bare process-wide bool would break here: every plugin using this framework
		 * builds its OWN `Pickup_Handler`, so a single flag would let only the FIRST
		 * plugin constructed in a request ever be checked, silently skipping every later
		 * plugin's own missing `$plugin` for the rest of the request — the exact defect
		 * issue #736 fixed for
		 * {@see \Woodev\Framework\Shipping\Checkout\Checkout_Handler::$pickup_declarations_reconciled}
		 * and issue #749 fixed for {@see self::$pickup_scope_reconciled}, which this
		 * property mirrors.
		 *
		 * @since 2.0.2
		 * @var array<string, true>
		 */
		private static array $location_context_wiring_reconciled = [];

		/**
		 * Plugin ids already reported for a missing {@see Selection_Scope} (issue #1100).
		 *
		 * Keyed by {@see self::$plugin_id}, never a bare bool, for the reason
		 * {@see self::$location_context_wiring_reconciled} gives.
		 *
		 * @since 2.0.2
		 * @var array<string, true>
		 */
		private static array $missing_scope_reported = [];

		/**
		 * Constructor.
		 *
		 * `$order_handler` and `$point_field_logical` are optional and go together: when
		 * either is omitted, full-point persistence is skipped entirely rather than the
		 * framework coining a key of its own — see
		 * {@see self::handle_checkout_order_processed()}.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Removed `$replace_address` and `$close_on_select` (Task 8, issue #362,
		 *              design S7, clean-break v2 line, ADR-005) — both are now STORE settings
		 *              read from {@see Pickup_Map_Settings::current()} at
		 *              {@see self::get_js_config()} time, never a per-carrier constructor
		 *              argument. A caller passing either positionally now passes the wrong
		 *              value into whichever later parameter shifted into its place.
		 * @since 2.0.2 Reports a missing `$plugin` via `_doing_it_wrong()`, under `WP_DEBUG`,
		 *              when the shop's Location Provider layer is otherwise active (issue
		 *              #746) — see {@see self::reconcile_location_context_wiring()}. Silent
		 *              until now: omitting `$plugin` degrades {@see self::location_context()}
		 *              to `null` and the browser's pickup picker to a DOM-read locality NAME
		 *              instead of the layer's namespaced KEY, with no difference in behaviour
		 *              on an unambiguous settlement — the exact silent regression the card
		 *              reports.
		 *
		 * @param string                      $plugin_id           plugin identifier (REST route +
		 *                                                          JS config global name).
		 * @param string                      $field_id            the §8 checkout field id holding
		 *                                                          the chosen point code.
		 * @param Point_Source                $source              the plugin's carrier
		 *                                                          pickup-point source; its
		 *                                                          {@see Point_Source::get_strategy()}
		 *                                                          is the single source of truth
		 *                                                          for the strategy — see the
		 *                                                          class docblock's first
		 *                                                          deviation.
		 * @param Map_Provider                $map_provider        the active map provider.
		 * @param array                       $default_location    the plugin's hardcoded
		 *                                                          default viewport — REQUIRED,
		 *                                                          see {@see self::$default_location}.
		 *                                                          Shape: `[ 'center' => [ float|int
		 *                                                          $lat, float|int $lng ], 'zoom' =>
		 *                                                          int ]`. Validated on
		 *                                                          construction; see
		 *                                                          {@see self::validate_default_location()}.
		 * @param Shipping_Order_Handler|null $order_handler   the plugin's order-meta
		 *                                                      accessor, holding its own
		 *                                                      logical→real key map. Omit to
		 *                                                      skip full-point persistence.
		 * @param string|null                 $point_field_logical the logical field name to store
		 *                                                          the full point under via
		 *                                                          {@see Shipping_Order_Handler::store_pickup_point()}.
		 *                                                          Omit to skip full-point
		 *                                                          persistence.
		 * @param array                       $point_icons         plugin-supplied icon URLs per
		 *                                                          point type (spec D-5); see
		 *                                                          {@see self::$point_icons}. Optional
		 *                                                          — a plugin that supplies none gets
		 *                                                          the framework's generic pin.
		 * @param string                      $accent_color        the plugin's default accent
		 *                                                          colour (spec D-15); see
		 *                                                          {@see self::$accent_color}.
		 *                                                          Optional — a plugin that supplies
		 *                                                          none inherits the framework's own
		 *                                                          default.
		 * @param string                      $setting_accent_color the merchant's own accent-colour
		 *                                                          setting (spec D-15); see
		 *                                                          {@see self::$setting_accent_color}.
		 *                                                          Optional, empty when unset.
		 * @param bool                        $search_enabled       whether the map offers an address
		 *                                                          search (Task 18, spec V-6); see
		 *                                                          {@see self::$search_enabled}.
		 *                                                          Optional, default `true`.
		 * @param bool                        $refresh_checkout     whether a confirmed selection
		 *                                                          refreshes the checkout; see
		 *                                                          {@see self::$refresh_checkout} for
		 *                                                          why the default is `false`, and
		 *                                                          for why this argument — unlike
		 *                                                          `$replace_address`/`$close_on_select`
		 *                                                          above — was NOT converted to a
		 *                                                          store setting.
		 * @param Selection_Scope|null        $selection_scope      the plugin's pickup-selection
		 *                                                          scope (issue #176); see
		 *                                                          {@see self::$selection_scope}.
		 *                                                          Appended LAST, after every other
		 *                                                          parameter — this constructor is
		 *                                                          already a known long positional
		 *                                                          list (#170), and reordering it
		 *                                                          here would break every existing
		 *                                                          caller. Omit to skip selection
		 *                                                          persistence entirely.
		 * @param Shipping_Plugin|null        $plugin               the owning plugin (Task 15;
		 *                                                          issue #159); see
		 *                                                          {@see self::$plugin}. Appended
		 *                                                          LAST, after `$selection_scope`,
		 *                                                          for the identical reason. Omit to
		 *                                                          skip Location Provider layer
		 *                                                          context entirely — every
		 *                                                          {@see Point_Query} then carries
		 *                                                          no record, and the browser config
		 *                                                          carries no `location` block,
		 *                                                          exactly as before this parameter
		 *                                                          existed. Omitting it while the
		 *                                                          shop's Location Provider layer is
		 *                                                          active reports once via
		 *                                                          `_doing_it_wrong()` under
		 *                                                          `WP_DEBUG` (issue #746); see
		 *                                                          {@see self::reconcile_location_context_wiring()}.
		 *
		 * @throws \InvalidArgumentException when `$default_location` does not have a valid
		 *                                    `center` (two floats/ints, lat within ±90, lng
		 *                                    within ±180) and a valid `zoom` (an int between
		 *                                    {@see self::MIN_ZOOM} and {@see self::MAX_ZOOM}).
		 */
		public function __construct(
			string $plugin_id,
			string $field_id,
			Point_Source $source,
			Map_Provider $map_provider,
			array $default_location,
			?Shipping_Order_Handler $order_handler = null,
			?string $point_field_logical = null,
			array $point_icons = [],
			string $accent_color = self::DEFAULT_ACCENT_COLOR,
			string $setting_accent_color = '',
			bool $search_enabled = true,
			bool $refresh_checkout = false,
			?Selection_Scope $selection_scope = null,
			?Shipping_Plugin $plugin = null
		) {
			self::validate_default_location( $default_location );

			$this->plugin_id            = $plugin_id;
			$this->field_id             = $field_id;
			$this->source               = $source;
			$this->map_provider         = $map_provider;
			$this->default_location     = $default_location;
			$this->order_handler        = $order_handler;
			$this->point_field_logical  = $point_field_logical;
			$this->point_icons          = $point_icons;
			$this->accent_color         = $accent_color;
			$this->setting_accent_color = $setting_accent_color;
			$this->search_enabled       = $search_enabled;
			$this->refresh_checkout     = $refresh_checkout;
			$this->selection_scope      = $selection_scope;
			$this->plugin               = $plugin;

			// «Доставка» tab (Task 4; issue #362): a constructed Pickup_Handler is the
			// signal the «Карта» section exists. See Shipping_Settings_Tab::declare_map_needed()'s
			// own docblock for why a Pickup_Handler built lazily, after `init` priority 25
			// already fired, is too late for the section to appear.
			Shipping_Settings_Tab::instance()->declare_map_needed();

			// Issue #746: a missing $plugin degrades pickup addressing to a DOM-read
			// locality NAME instead of the Location Provider layer's namespaced KEY —
			// silently, unless the layer is actually active. See
			// self::reconcile_location_context_wiring()'s own docblock for why this runs
			// here rather than in register(), and why the gate is keyed by plugin id.
			$this->reconcile_location_context_wiring();
		}

		/**
		 * The class the active theme wants on a button — `wp-element-button` on a block theme,
		 * `''` otherwise (issue #379).
		 *
		 * Asked of WooCommerce, the way its own templates style their buttons
		 * (`wc_wp_theme_get_element_class_name( 'button' )`, `includes/wc-conditional-functions.php`,
		 * `@since 7.0.1`): the checkout trigger then takes the site's button padding, size, font and
		 * radius, while pickup.css keeps only the accent colour and the states. The function is
		 * guarded because the framework supports WooCommerce 7.0.0, which predates it.
		 *
		 * Sanitised to a class-name token list (letters, digits, `_`, `-`, single spaces): the
		 * value is written into a `className` on the client, and WooCommerce's function is
		 * backed by a theme-level hook.
		 *
		 * @since 2.0.2
		 *
		 * @return string space-separated class tokens, or `''`.
		 */
		private function resolve_theme_button_class(): string {
			if ( ! function_exists( 'wc_wp_theme_get_element_class_name' ) ) {
				return '';
			}

			$raw    = (string) wc_wp_theme_get_element_class_name( 'button' );
			$tokens = [];

			foreach ( preg_split( '/\s+/', $raw, -1, PREG_SPLIT_NO_EMPTY ) as $token ) {
				$token = (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $token );

				if ( '' !== $token ) {
					$tokens[] = $token;
				}
			}

			return implode( ' ', $tokens );
		}

		/**
		 * Resolves the map's accent colour: the store's «Карта»-tab setting
		 * ({@see Pickup_Map_Settings::SETTING_ACCENT_COLOR}), else the constructor's merchant
		 * setting, else the plugin's default, else the framework's (spec D-15, issue #379). Filterable, and sanitised AFTER the
		 * filter — a filter is an untrusted input on a path that ends in CSS; sanitising
		 * only the merchant setting and the plugin default would let a filter returning
		 * garbage reach `setProperty()` unvalidated.
		 *
		 * Lowercasing happens HERE, exactly once, on the final resolved value — regardless
		 * of which branch produced it — and nowhere else. `sanitize_hex_color()` (verified
		 * against WordPress core) does NOT itself lower-case; it returns a matching value
		 * byte-for-byte and `null` otherwise. Without this explicit step, a plugin default
		 * of `#FCE000` would reach the browser uppercase.
		 *
		 * @since 2.0.2
		 *
		 * @return string a valid, lower-cased hex colour, never an empty string.
		 */
		private function resolve_accent_color(): string {
			// Issue #379: the store's «Карта»-tab value comes first. An empty one — the
			// default — is "no store override", and so is one that is not a hex colour
			// (hand-edited option): either falls through to the constructor's value, then to
			// the carrier's default. Checked against sanitize_hex_color() HERE rather than
			// trusting the save-time validator, because an option row can be written by anything.
			$store_value = (string) Pickup_Map_Settings::current()->get_value( Pickup_Map_Settings::SETTING_ACCENT_COLOR );

			if ( '' !== (string) sanitize_hex_color( $store_value ) ) {
				$candidate = $store_value;
			} else {
				$candidate = '' !== $this->setting_accent_color ? $this->setting_accent_color : $this->accent_color;
			}

			/**
			 * Filters the pickup map's accent colour.
			 *
			 * @since 2.0.2
			 *
			 * @param string $colour resolved colour, before sanitisation.
			 */
			$filtered = (string) apply_filters( 'woodev_pickup_accent_color', $candidate );

			$sanitized = sanitize_hex_color( $filtered )
				?: ( sanitize_hex_color( $this->accent_color ) ?: self::DEFAULT_ACCENT_COLOR );

			return strtolower( $sanitized );
		}

		/**
		 * Resolves the surface colour text is drawn ON — the CTA, the counter badges, the
		 * filter chip — derived from {@see self::resolve_accent_color()} via
		 * {@see self::derive_accent_fill()} (issue #203), then filterable and sanitised
		 * exactly like the accent itself.
		 *
		 * Computed server-side, once, and shipped as a literal hex value — never mirrored as
		 * a second formula in `pickup-geo.js`. This repo already rejected a mirrored-evaluator
		 * shape for the pickup feature once (SP-5's `Constraint_Checker`: the client renders
		 * the server's verdict, it never re-implements COD/weight rules) specifically to avoid
		 * the maintenance a mirrored evaluator carries; the same reasoning applies here. The
		 * client (`pickup-panels.js`'s `applyAccentColor()`) only re-validates this value via
		 * `safeColor()` before writing it to the CSSOM — the exact same defense-in-depth
		 * re-validation `accentColor` itself already gets, never a second darken/contrast-ratio
		 * implementation.
		 *
		 * @since 2.0.2
		 *
		 * @return string a valid, lower-cased hex colour, never an empty string.
		 */
		private function resolve_accent_fill_color(): string {
			$accent  = $this->resolve_accent_color();
			$derived = self::derive_accent_fill( $accent );

			/**
			 * Filters the pickup map's accent FILL colour — the surface under
			 * contrast-coloured text (issue #203).
			 *
			 * @since 2.0.2
			 *
			 * @param string $fill_color the derived fill, before sanitisation.
			 * @param string $accent     the resolved accent colour it was derived from.
			 */
			$filtered = (string) apply_filters( 'woodev_pickup_accent_fill_color', $derived['fill'], $accent );

			$sanitized = sanitize_hex_color( $filtered ) ?: $derived['fill'];

			return strtolower( $sanitized );
		}

		/**
		 * Resolves the text/icon colour paired with
		 * {@see self::resolve_accent_fill_color()} — white or black, whichever
		 * {@see self::derive_accent_fill()} chose (issue #203). Filterable and sanitised the
		 * same way, and independently overridable: a plugin/merchant may override just the
		 * contrast without touching the fill, or vice versa.
		 *
		 * @since 2.0.2
		 *
		 * @return string a valid, lower-cased hex colour, never an empty string.
		 */
		private function resolve_accent_contrast_color(): string {
			$accent  = $this->resolve_accent_color();
			$derived = self::derive_accent_fill( $accent );

			/**
			 * Filters the pickup map's accent-fill CONTRAST colour — the text/icon colour
			 * drawn on {@see self::resolve_accent_fill_color()} (issue #203).
			 *
			 * @since 2.0.2
			 *
			 * @param string $contrast_color the derived contrast, before sanitisation.
			 * @param string $accent         the resolved accent colour it was derived from.
			 */
			$filtered = (string) apply_filters( 'woodev_pickup_accent_contrast_color', $derived['contrast'], $accent );

			$sanitized = sanitize_hex_color( $filtered ) ?: $derived['contrast'];

			return strtolower( $sanitized );
		}

		/**
		 * Expands a 3- or 6-digit hex colour (`#` optional) to its `[ R, G, B ]` byte
		 * triplet — the same shorthand expansion `wc_hex_darker()`'s own `wc_rgb_from_hex()`
		 * performs (`wc-formatting-functions.php`, verified against WooCommerce core), so a
		 * value already sanitised by {@see self::resolve_accent_color()} (which preserves
		 * shorthand rather than expanding it) darkens and measures identically to how
		 * WooCommerce itself would.
		 *
		 * @since 2.0.2
		 *
		 * @param string $hex a 3- or 6-digit hex colour, `#` optional.
		 * @return int[] `[ R, G, B ]`, each 0-255.
		 */
		private static function hex_to_rgb( string $hex ): array {
			$hex = str_replace( '#', '', $hex );
			$hex = (string) preg_replace( '/^(.)(.)(.)$/', '$1$1$2$2$3$3', $hex );

			return [
				hexdec( substr( $hex, 0, 2 ) ),
				hexdec( substr( $hex, 2, 2 ) ),
				hexdec( substr( $hex, 4, 2 ) ),
			];
		}

		/**
		 * Darkens `$hex` by `$percent`, channel-by-channel — a byte-for-byte port of
		 * `wc_hex_darker()` (`wc-formatting-functions.php`, verified against WooCommerce
		 * core): each channel loses `round( ( $v / 100 ) * $percent )` of itself, PHP's own
		 * half-away-from-zero rounding. A port rather than a call to the real function
		 * because this class has no runtime dependency on WooCommerce being loaded elsewhere
		 * ({@see self::wc_cart()} probes for WC() lazily for the same reason).
		 *
		 * MUST stay byte-for-byte identical to `wc_hex_darker()` — issue #203 is explicit
		 * that the framework's own darkening curve must match WooCommerce's, not invent a
		 * different one; a future WC update changing that function's rounding would need this
		 * one updated to match.
		 *
		 * @since 2.0.2
		 *
		 * @param string $hex     a 3- or 6-digit hex colour, `#` optional.
		 * @param int    $percent 0-100.
		 * @return string a 6-digit hex colour (lower-cased, leading `#`).
		 */
		private static function darken_hex_color( string $hex, int $percent ): string {
			[ $r, $g, $b ] = self::hex_to_rgb( $hex );
			$color         = '#';

			foreach ( [ $r, $g, $b ] as $channel ) {
				$darkened = $channel - (int) round( ( $channel / 100 ) * $percent );
				$color   .= str_pad( dechex( $darkened ), 2, '0', STR_PAD_LEFT );
			}

			return $color;
		}

		/**
		 * WCAG relative luminance of `$hex` — gamma-linearized channels combined with the
		 * Rec.709 luma weights, the SAME formula `pickup-geo.js`'s `contrastFor()` uses
		 * client-side for the IDENTITY contrast decision (spec D-15). This does not
		 * duplicate `contrastFor()`'s own logic: `contrastFor()` picks whichever of
		 * black/white wins a luminance-crossover comparison (correct for identity — "which
		 * reads better"), which is a DIFFERENT question from "does this reach an actual
		 * 4.5:1 ratio" (both options can lose that, or both can win it) — the question
		 * {@see self::contrast_ratio()} answers for the fill.
		 *
		 * @since 2.0.2
		 *
		 * @param string $hex a 3- or 6-digit hex colour, `#` optional.
		 * @return float 0.0-1.0.
		 */
		private static function relative_luminance( string $hex ): float {
			$linearize = static function ( int $channel ): float {
				$s = $channel / 255;

				return $s <= 0.03928 ? $s / 12.92 : ( ( $s + 0.055 ) / 1.055 ) ** 2.4;
			};

			[ $r, $g, $b ] = self::hex_to_rgb( $hex );

			return 0.2126 * $linearize( $r ) + 0.7152 * $linearize( $g ) + 0.0722 * $linearize( $b );
		}

		/**
		 * WCAG contrast ratio between two colours: `( L_lighter + 0.05 ) / ( L_darker + 0.05 )`
		 * — always >= 1.0, regardless of argument order.
		 *
		 * @since 2.0.2
		 *
		 * @param string $hex_a a 3- or 6-digit hex colour, `#` optional.
		 * @param string $hex_b a 3- or 6-digit hex colour, `#` optional.
		 * @return float
		 */
		private static function contrast_ratio( string $hex_a, string $hex_b ): float {
			$luminance_a = self::relative_luminance( $hex_a );
			$luminance_b = self::relative_luminance( $hex_b );

			$lighter = max( $luminance_a, $luminance_b );
			$darker  = min( $luminance_a, $luminance_b );

			return ( $lighter + 0.05 ) / ( $darker + 0.05 );
		}

		/**
		 * Derives the fill/contrast pair for text drawn ON the accent (issue #203):
		 *
		 * 1. White already clears {@see self::FILL_TEXT_CONTRAST_MIN} on `$accent` -> white
		 *    on the accent, unchanged.
		 * 2. Else darken `$accent` in {@see self::FILL_DARKEN_STEP_PERCENT} steps up to
		 *    {@see self::FILL_DARKEN_MAX_PERCENT} ({@see self::darken_hex_color()}) until
		 *    white clears the threshold on the darkened colour -> white on that.
		 * 3. Else -> black on the UNDARKENED accent (see {@see self::FILL_DARKEN_MAX_PERCENT}'s
		 *    own docblock for why 30% is the right ceiling, not a compromise).
		 *
		 * Pure and static — output depends only on `$accent` — per this codebase's own
		 * convention for pure methods.
		 *
		 * @since 2.0.2
		 *
		 * @param string $accent a sanitised, already-resolved accent colour (see
		 *                       {@see self::resolve_accent_color()}).
		 * @return array{fill: string, contrast: string} lower-cased hex colours.
		 */
		private static function derive_accent_fill( string $accent ): array {
			if ( self::contrast_ratio( '#ffffff', $accent ) >= self::FILL_TEXT_CONTRAST_MIN ) {
				return [
					'fill'     => strtolower( $accent ),
					'contrast' => '#ffffff',
				];
			}

			for (
				$percent = self::FILL_DARKEN_STEP_PERCENT;
				$percent <= self::FILL_DARKEN_MAX_PERCENT;
				$percent += self::FILL_DARKEN_STEP_PERCENT
			) {
				$darkened = self::darken_hex_color( $accent, $percent );

				if ( self::contrast_ratio( '#ffffff', $darkened ) >= self::FILL_TEXT_CONTRAST_MIN ) {
					return [
						'fill'     => strtolower( $darkened ),
						'contrast' => '#ffffff',
					];
				}
			}

			return [
				'fill'     => strtolower( $accent ),
				'contrast' => '#000000',
			];
		}

		/**
		 * Validates a plugin's default-viewport argument, throwing when it is not
		 * something the map can actually render — an obligation that silently accepts
		 * nonsense is not an obligation (spec D-7).
		 *
		 * `center` accepts an int OR a float for each coordinate — a whole-degree city
		 * centre (e.g. `56`) is just as valid a latitude as `55.75` — but the VALUE must be
		 * a real number, not a numeric string. `zoom` must be an `int` (not a numeric
		 * string, not a float) within {@see self::MIN_ZOOM}..{@see self::MAX_ZOOM}
		 * inclusive — the same range the map provider itself is configured with, so a
		 * default the map would refuse to honour can never be constructed.
		 *
		 * @since 2.0.2
		 *
		 * @param array $default_location the raw constructor argument to validate.
		 *
		 * @throws \InvalidArgumentException on any of the failures documented above.
		 *
		 * @return void
		 */
		private static function validate_default_location( array $default_location ): void {
			if ( ! array_key_exists( 'center', $default_location )
				|| ! array_key_exists( 'zoom', $default_location ) ) {
				throw new \InvalidArgumentException(
					'$default_location must have both a "center" and a "zoom" key.'
				);
			}

			$center = $default_location['center'];

			if ( ! is_array( $center ) || 2 !== count( $center )
				|| ! array_key_exists( 0, $center ) || ! array_key_exists( 1, $center ) ) {
				throw new \InvalidArgumentException(
					'$default_location["center"] must be a two-element [ lat, lng ] array.'
				);
			}

			[ $lat, $lng ] = array_values( $center );

			if ( ! is_int( $lat ) && ! is_float( $lat ) ) {
				throw new \InvalidArgumentException(
					'$default_location["center"][0] (latitude) must be an int or a float.'
				);
			}

			if ( ! is_int( $lng ) && ! is_float( $lng ) ) {
				throw new \InvalidArgumentException(
					'$default_location["center"][1] (longitude) must be an int or a float.'
				);
			}

			// NAN fails EVERY comparison (including against itself), so `$lat < -90.0` and
			// `$lat > 90.0` are both false for it — the range check below would silently let
			// a NaN latitude through. INF/-INF pass `is_float()` but fail the range check
			// anyway; `is_finite()` catches both in one place before either value can reach
			// `wp_json_encode()`, which cannot represent NAN/INF at all.
			if ( ! is_finite( (float) $lat ) ) {
				throw new \InvalidArgumentException(
					'$default_location["center"][0] (latitude) must be a finite number.'
				);
			}

			if ( ! is_finite( (float) $lng ) ) {
				throw new \InvalidArgumentException(
					'$default_location["center"][1] (longitude) must be a finite number.'
				);
			}

			if ( $lat < -90.0 || $lat > 90.0 ) {
				throw new \InvalidArgumentException(
					'$default_location["center"][0] (latitude) must be between -90 and 90.'
				);
			}

			if ( $lng < -180.0 || $lng > 180.0 ) {
				throw new \InvalidArgumentException(
					'$default_location["center"][1] (longitude) must be between -180 and 180.'
				);
			}

			$zoom = $default_location['zoom'];

			if ( ! is_int( $zoom ) ) {
				throw new \InvalidArgumentException( '$default_location["zoom"] must be an int.' );
			}

			if ( $zoom < self::MIN_ZOOM || $zoom > self::MAX_ZOOM ) {
				throw new \InvalidArgumentException(
					sprintf(
						'$default_location["zoom"] must be between %d and %d.',
						self::MIN_ZOOM,
						self::MAX_ZOOM
					)
				);
			}
		}

		/**
		 * Normalises {@see self::$point_icons} into the shape the browser receives, once,
		 * at config-build time (spec D-5):
		 *
		 * - a type whose `default` is missing entirely is dropped — the framework never
		 *   invents a placeholder icon;
		 * - every URL is run through `esc_url_raw()` — this is a JSON payload, not HTML,
		 *   so `esc_url_raw()`, never `esc_url()` (which would turn a querystring `&` into
		 *   `&#038;`);
		 * - a `default` that survives escaping as an empty string (e.g. a `javascript:`
		 *   URL, which WordPress's own bad-protocol stripping collapses to `''`) drops the
		 *   whole type too — an icon pointing at `""` is not a usable icon;
		 * - `active` falls back to the (already-escaped) `default` when the plugin supplied
		 *   only one image per type (CDEK's shape: active state expressed by CSS size
		 *   alone, see the class docblock's D-5 reference).
		 *
		 * @since 2.0.2
		 *
		 * @return array<string, array{default: string, active: string}>
		 */
		private function normalized_point_icons(): array {
			$normalized = [];

			foreach ( $this->point_icons as $type => $urls ) {
				if ( ! is_array( $urls ) || empty( $urls['default'] ) || ! is_string( $urls['default'] ) ) {
					continue;
				}

				$default = esc_url_raw( $urls['default'] );

				if ( '' === $default ) {
					continue;
				}

				$active = ( ! empty( $urls['active'] ) && is_string( $urls['active'] ) )
					? esc_url_raw( $urls['active'] )
					: $default;

				$normalized[ $type ] = [
					'default' => $default,
					'active'  => '' !== $active ? $active : $default,
				];
			}

			return $normalized;
		}

		/**
		 * Builds the sidebar-list/point-card glyph overrides, keyed by point type code (issue
		 * #171). Applies `woodev_pickup_map_point_glyphs` ONCE, over a plugin-declared static
		 * map — the SAME travel path {@see self::normalized_point_icons()} already established
		 * for `pointIcons` (a plugin knows its own carrier's type-code vocabulary ahead of
		 * time; which SPECIFIC points arrive per request is dynamic, but the vocabulary of
		 * TYPES is not) — rather than a per-point filter re-run for every point in a list of up
		 * to 300.
		 *
		 * A returned value is normalised into exactly one of two shapes the client can act on
		 * without sniffing:
		 * - one of {@see self::BUILTIN_GLYPHS} ('warehouse'|'package') — the OTHER built-in
		 *   glyph, `{ glyph: <key>, markup: null }`;
		 * - any other non-empty string — treated as raw SVG markup, sanitised through
		 *   {@see self::sanitize_glyph_markup()} and emitted as `{ glyph: null, markup:
		 *   <sanitised> }`. A value that sanitises down to nothing usable (no `<svg` tag
		 *   survived) drops the whole type — the client's own `warehouse` default still
		 *   applies, the framework never emits a broken/empty override.
		 *
		 * A type this filter never mentions is simply absent from the result — the client
		 * defaults it to `warehouse` on its own (see `pickup-panels.js`'s `pointGlyphMarkup()`);
		 * this method never fabricates an entry.
		 *
		 * @since 2.0.2
		 *
		 * @return array<string, array{glyph: string|null, markup: string|null}>
		 */
		private function normalized_point_glyphs(): array {
			/**
			 * Filters the per-type glyph overrides for the pickup point sidebar list and card
			 * (issue #195). The framework's own default for every type is `warehouse` — it
			 * never guesses a glyph from a carrier's type CODE, so a plugin whose points read
			 * as parcel lockers (a `POSTAMAT`, a `LOCKER`, ...) must say so explicitly here.
			 *
			 * Two ways to reach the two outcomes a plugin can want:
			 * - `'PACKAGE_TYPE_CODE' => 'package'` swaps in the framework's OTHER built-in
			 *   glyph;
			 * - `'CUSTOM_TYPE_CODE' => '<svg viewBox="0 0 24 24">...</svg>'` supplies raw
			 *   markup of its own, run through {@see self::sanitize_glyph_markup()} before it
			 *   ever reaches the browser.
			 *
			 * @since 2.0.2
			 *
			 * @param array<string, string> $glyphs   Empty by default — the framework declares
			 *                                         no overrides of its own. Keyed by point
			 *                                         type code; each value is either a
			 *                                         {@see self::BUILTIN_GLYPHS} key or raw
			 *                                         SVG markup.
			 * @param string                $plugin_id The plugin the map belongs to.
			 */
			$raw = apply_filters( 'woodev_pickup_map_point_glyphs', [], $this->plugin_id );

			$normalized = [];

			if ( ! is_array( $raw ) ) {
				return $normalized;
			}

			foreach ( $raw as $type => $value ) {
				if ( ! is_string( $type ) || '' === $type || ! is_string( $value ) || '' === $value ) {
					continue;
				}

				if ( in_array( $value, self::BUILTIN_GLYPHS, true ) ) {
					$normalized[ $type ] = [
						'glyph'  => $value,
						'markup' => null,
					];

					continue;
				}

				$markup = self::sanitize_glyph_markup( $value );

				if ( '' === $markup ) {
					continue; // Nothing safe/usable survived — the client's own `warehouse` default still applies.
				}

				$normalized[ $type ] = [
					'glyph'  => null,
					'markup' => $markup,
				];
			}

			return $normalized;
		}

		/**
		 * Sanitises a plugin-supplied raw SVG glyph override.
		 *
		 * `wp_kses_post()`'s own default allowlist has no `<svg>` element at all — every tag
		 * inside a genuine icon would be stripped, leaving nothing — so this runs
		 * {@see wp_kses()} against a small, deliberately narrow SVG-shape allowlist instead
		 * (the handful of elements/attributes a simple icon actually uses: `svg`, `path`,
		 * `circle`, `ellipse`, `rect`, `line`, `polyline`, `polygon`, `g`). No scripting
		 * surface is allowed in either direction: no `<script>`, no `on*` event attributes, no
		 * `href`/`xlink:href` (which could carry a `javascript:` URI via `<use>`) — an icon
		 * glyph has no legitimate need for any of the three.
		 *
		 * Returns `''`, never the unsanitised input, whenever the result carries no `<svg` tag
		 * at all — a plugin returning plain text, or markup `wp_kses()` stripped down to
		 * nothing, is not a usable icon; the caller ({@see self::normalized_point_glyphs()})
		 * drops the whole override rather than shipping a broken/empty chip to the browser.
		 *
		 * @since 2.0.2
		 *
		 * @param string $markup raw candidate markup from `woodev_pickup_map_point_glyphs`.
		 *
		 * @return string Sanitised markup, or `''` when nothing safe/usable survived.
		 */
		private static function sanitize_glyph_markup( string $markup ): string {
			$core_presentation_attrs = [
				'fill'            => true,
				'stroke'          => true,
				'stroke-width'    => true,
				'stroke-linecap'  => true,
				'stroke-linejoin' => true,
				'class'           => true,
			];

			$allowed_svg_html = [
				'svg'      => $core_presentation_attrs + [
					'xmlns'       => true,
					'viewbox'     => true,
					'width'       => true,
					'height'      => true,
					'aria-hidden' => true,
					'focusable'   => true,
				],
				'path'     => $core_presentation_attrs + [ 'd' => true ],
				'circle'   => $core_presentation_attrs + [
					'cx' => true,
					'cy' => true,
					'r' => true,
				],
				'ellipse'  => $core_presentation_attrs + [
					'cx' => true,
					'cy' => true,
					'rx' => true,
					'ry' => true,
				],
				'rect'     => $core_presentation_attrs + [
					'x'      => true,
					'y'      => true,
					'width'  => true,
					'height' => true,
					'rx'     => true,
					'ry'     => true,
				],
				'line'     => $core_presentation_attrs + [
					'x1' => true,
					'y1' => true,
					'x2' => true,
					'y2' => true,
				],
				'polyline' => $core_presentation_attrs + [ 'points' => true ],
				'polygon'  => $core_presentation_attrs + [ 'points' => true ],
				'g'        => $core_presentation_attrs + [ 'transform' => true ],
			];

			$sanitized = wp_kses( $markup, $allowed_svg_html );

			return ( false !== stripos( $sanitized, '<svg' ) ) ? $sanitized : '';
		}

		/**
		 * Builds the JS-safe config the browser mounts the picker from.
		 *
		 * Never emits a carrier credential, a callable, or the {@see Point_Source} instance
		 * itself — mirrors
		 * {@see \Woodev\Framework\Shipping\Checkout\Checkout_Config}'s discipline. See the
		 * class docblock for why `strategy` always comes from the source and
		 * `replaceAddress` never carries a resolved target. `restRoot` is the points
		 * COLLECTION url (see {@see self::rest_root()}); the client concatenates `/{id}`
		 * for the single-point detail route.
		 *
		 * @since 2.0.2
		 *
		 * @return array{
		 *     fieldId: string,
		 *     strategy: string,
		 *     provider: string,
		 *     restRoot: string,
		 *     nonce: string,
		 *     nonceNodeId: string,
		 *     i18n: array<string, string>,
		 *     chosenAddress: string,
		 *     defaultLocation: array{center: array{0: float|int, 1: float|int}, zoom: int},
		 *     pointIcons: array<string, array{default: string, active: string}>,
		 *     pointGlyphs: array<string, array{glyph: string|null, markup: string|null}>,
		 *     mapConfig: array<string, mixed>,
		 *     distanceUnitSystem: 'metric'|'imperial',
		 *     replaceAddress: array{enabled: bool, billingOnly: bool},
		 *     selection: array{close: bool, refreshCheckout: bool},
		 *     accentColor: string,
		 *     accentFillColor: string,
		 *     accentContrastColor: string,
		 *     themeButtonClass: string,
		 *     modal: array{width: int, bodyHeight: string},
		 *     search: bool,
		 *     location?: array{current: array{key: string}}
		 * }
		 */
		public function get_js_config(): array {
			return $this->build_js_config( true );
		}

		/**
		 * Builds the picker's JS config, with or without the VISITOR's state.
		 *
		 * The visitor's state — the remembered selections, the chosen address and the customer's
		 * location record — is read from the session and the customer store. The storefront wants
		 * it; the admin order wizard (#970) is not the buyer and must not read (nor, through the
		 * store's session repopulation, touch) the administrator's own, so it asks without it.
		 *
		 * @since 2.0.2
		 *
		 * @param bool $with_visitor_state whether to read the visitor's session-backed state.
		 *
		 * @return array<string, mixed> see {@see self::get_js_config()} for the shape.
		 */
		private function build_js_config( bool $with_visitor_state ): array {
			$strings = [
				'modalTitle'     => __( 'Choose a pickup point', 'woodev-plugin-framework' ),
				'close'          => __( 'Close', 'woodev-plugin-framework' ),
				'select'         => __( 'Choose this point', 'woodev-plugin-framework' ),
				'loading'        => __( 'Loading pickup points…', 'woodev-plugin-framework' ),
				'error'          => __(
					'Could not load pickup points. Please try again.',
					'woodev-plugin-framework'
				),
				'mapUnavailable' => __(
					'The map is unavailable right now, but you can choose a pickup point from the list.',
					'woodev-plugin-framework'
				),
				'noResults'      => __( 'No results found.', 'woodev-plugin-framework' ),
				'blocked'        => __(
					'This pickup point is not available for your order.',
					'woodev-plugin-framework'
				),
				// Consumed by the mount script (Task 12), not by the modal shell or the map
				// provider — see Pickup_Mount's own docblock for why it reads these keys.
				'trigger'        => __( 'Select a pickup point', 'woodev-plugin-framework' ),
				'retry'          => __( 'Try again', 'woodev-plugin-framework' ),
				'upstreamError'  => __(
					'The pickup point service is temporarily unavailable. Please try again later.',
					'woodev-plugin-framework'
				),
				'rateLimited'    => __(
					'Too many requests. Please wait a moment and try again.',
					'woodev-plugin-framework'
				),
				'notFound'       => __(
					'This pickup point can no longer be found. Please choose another one.',
					'woodev-plugin-framework'
				),
				// Consumed by the map provider scripts (Tasks 13/14), not by this handler or
				// the modal shell — a missing key here renders BLANK in the provider's UI
				// rather than throwing, so every one must stay exact: the provider reads them
				// by name, never falls back to a hardcoded default.
				'drawerTitle'    => __( 'Pickup points in this area', 'woodev-plugin-framework' ),
				// The sidebar toggle's SECOND name (#168): it opens the drawer when closed
				// (`drawerTitle` above) and collapses it back to the map when open. Also the
				// visible text of the mobile open-list bar, the one state that renders it.
				'showMap'        => __( 'Show map', 'woodev-plugin-framework' ),
				'howToGet'       => __( 'Getting there', 'woodev-plugin-framework' ),
				'paymentMethods' => __( 'Payment methods', 'woodev-plugin-framework' ),
				'workTime'       => __( 'Opening hours', 'woodev-plugin-framework' ),
				// The hint behind the info icon next to `workTime` (#152): the schedule is the
				// carrier's own, in the POINT's time zone, never converted to the buyer's.
				'workTimeNote'   => __( 'Local time at the pickup point', 'woodev-plugin-framework' ),
				'phone'          => __( 'Phone', 'woodev-plugin-framework' ),
				'maxWeight'      => __( 'Maximum weight', 'woodev-plugin-framework' ),
				'allTypes'       => __( 'All point types', 'woodev-plugin-framework' ),
				'detailsError'   => __(
					'Could not load the pickup point details. You can still choose it.',
					'woodev-plugin-framework'
				),
				// Consumed by the panels (Tasks 12-15), not by this handler or the modal
				// shell — same "renders blank, never a hardcoded fallback" contract as the
				// keys above.
				// Task 15 (spec V-12): the point card's "Адрес" section title. Distinct
				// from `yourAddress` below, which labels the SEARCH field, not a card section.
				'address'          => __( 'Address', 'woodev-plugin-framework' ),
				'services'         => __( 'Services', 'woodev-plugin-framework' ),
				'yourAddress'      => __( 'Your address', 'woodev-plugin-framework' ),
				/* translators: %s: the searched address. */
				'nearestTo'        => __( 'Nearest to “%s”', 'woodev-plugin-framework' ),
				'resetSearch'      => __( 'Reset', 'woodev-plugin-framework' ),
				'nothingNearby'    => __(
					'There are no pickup points near this address.',
					'woodev-plugin-framework'
				),
				'showNearest'      => __( 'Show the nearest', 'woodev-plugin-framework' ),
				'continueCheckout' => __( 'Continue to checkout', 'woodev-plugin-framework' ),
				'zoomIn'           => __(
					'Zoom in to see pickup points',
					'woodev-plugin-framework'
				),
				// #1432: the map could not place the buyer's city (geocoder gave no answer and the
				// location record has no coordinates). Shown instead of a silent Moscow.
				'cityUnresolved'   => __(
					'Could not determine the city on the map — enter an address in the search',
					'woodev-plugin-framework'
				),
				'sectionPoints'    => __( 'Pickup points', 'woodev-plugin-framework' ),
				'sectionAddresses' => __( 'Addresses', 'woodev-plugin-framework' ),
				'filterTypes'      => __( 'Point type', 'woodev-plugin-framework' ),
				'emptyInView'      => __( 'No pickup points in this area', 'woodev-plugin-framework' ),
				// Task 17 (spec V-5): a genuinely empty LOCALITY, distinct from `emptyInView`
				// (a viewport-strategy "none in THIS VIEW" statement) and from `noResults`
				// (a search found nothing) — an empty result is domain language (Russian Post
				// has no pickup points, it has post offices), which is exactly why this whole
				// map passes through the filter below rather than the framework guessing at
				// carrier-specific wording itself.
				'emptyLocality'    => __(
					'There are no pickup points in the selected locality',
					'woodev-plugin-framework'
				),
				// The checkout trigger's second state (Task 20) — a customer who has
				// already chosen a point sees this instead of `trigger`.
				'triggerChange'    => __( 'Choose a different pickup point', 'woodev-plugin-framework' ),
				// The chosen-address block's label (issue #274 item 2) — consumed by the mount
				// script, not by the modal shell or the map provider, exactly like `trigger`/
				// `triggerChange` above. Mirrors the reference plugins' own wording (Yandex:
				// «Выбранный ПВЗ:»; this framework is carrier-agnostic, so it says "point").
				'chosenPointAddress' => __( 'Chosen pickup point:', 'woodev-plugin-framework' ),
				// Issue #308 item 4 (adversarial review of #274 item 3): with a field mounting
				// a trigger into BOTH placements at once, the two buttons share the exact same
				// visible text — a screen-reader user tabbing between them hears two identical
				// button names with nothing telling them apart. Neither string is ever shown to
				// a sighted customer (see `pickup-mount.js`'s own `syncTriggerLabel()` /
				// `placementAriaContext()` — these feed `aria-label` only, appended to the
				// visible text, never replacing it), so nothing here changes what a sighted
				// customer reads.
				'triggerReviewContext' => __( 'in the order summary', 'woodev-plugin-framework' ),
				'triggerRateContext'   => __( 'next to the selected shipping method', 'woodev-plugin-framework' ),
				// Task 14 (spec V-13): the zoom control's two `aria-label`s. Distinct from
				// `zoomIn` above, which labels the unrelated "zoom in to see points" bbox
				// message — reusing it here would have mislabelled the button with a full
				// sentence about a different situation.
				'zoomInLabel'      => __( 'Zoom in', 'woodev-plugin-framework' ),
				'zoomOutLabel'     => __( 'Zoom out', 'woodev-plugin-framework' ),
				// Task 4: the three states of the server round-trip behind a confirmed
				// selection. `selectFailed` is deliberately NOT the generic `error` string
				// above: that one is worded for a failed points FETCH ("не удалось загрузить
				// пункты") and, shown under a button the customer has just pressed to CONFIRM
				// a point, would describe the wrong operation entirely.
				'confirming'       => __( 'Checking…', 'woodev-plugin-framework' ),
				// Issue #223: a SEPARATE CTA state from `confirming` above — the card reads this
				// while the viewport strategy's own lazy detail fetch (issue #219) is in flight for
				// the point currently shown, checking whether the sparse listing's
				// permissive-by-omission verdict still holds, NOT while a confirmation is already
				// on its way to the server. See `pickup-panels.js`'s own `setVerdictPending()`
				// docblock for why the two states are tracked, and released, independently.
				'checkingAvailability' => __( 'Checking availability…', 'woodev-plugin-framework' ),
				'selectFailed'     => __(
					'Could not confirm your choice. Please try again.',
					'woodev-plugin-framework'
				),
				// #297: the `ownsChrome` counterpart of `selectFailed` above. Under an embedded
				// provider the confirm control belongs to the carrier's own widget — Почта's, the
				// case that surfaced this, disables it the instant it is pressed and never
				// re-enables it — so "Попробуйте ещё раз" invites the customer to repeat an action
				// they no longer have. The RULE this encodes is general, not a Почта workaround:
				// under `ownsChrome` the framework must never promise a repeat of an action it does
				// not control. This string points at what stays available instead — the carrier's
				// list/map is still live, only that one confirm press failed — never at retrying
				// the confirm itself. `finishSelection()`'s no-panels branch is the only caller
				// (see {@see selectionErrorKey()} on the JS side, which picks this key over
				// `selectFailed` precisely when `panels` is null).
				'selectFailedEmbedded' => __(
					'Could not confirm your choice. Please choose a point again.',
					'woodev-plugin-framework'
				),
				// A 403 on the select route is not the customer's fault and not retryable in
				// place — the page's nonce has outlived the session it was minted for.
				'stalePage'        => __(
					'This page is out of date. Refresh it and choose a pickup point again.',
					'woodev-plugin-framework'
				),
				// Issue #646: the distance-to-pickup-point label's unit words, read by
				// pickup-geo.js's `formatDistance()` instead of that file choosing its own
				// English/Russian words from a hardcoded `'ru' === lang` branch — the last
				// place on the storefront where a customer-facing string bypassed this
				// catalogue entirely (see `$distance_unit_system` below for the SYSTEM half
				// of the same decision).
				/* translators: abbreviation for metres, shown after a distance number. */
				'distanceMeters'     => _x( 'm', 'distance unit abbreviation: metres', 'woodev-plugin-framework' ),
				/* translators: abbreviation for kilometres, shown after a distance number. */
				'distanceKilometers' => _x( 'km', 'distance unit abbreviation: kilometres', 'woodev-plugin-framework' ),
				/* translators: abbreviation for miles, shown after a distance number. */
				'distanceMiles'      => _x( 'mi', 'distance unit abbreviation: miles', 'woodev-plugin-framework' ),
			];

			/**
			 * Filters every customer-facing string the pickup map renders.
			 *
			 * An empty result is domain language, not framework language — Russian Post has no
			 * pickup points, it has post offices, so `emptyLocality`'s framework default above
			 * is wrong text for it. Rather than growing a second, parallel `messages` array
			 * beside this one, the assembled string map IS the override surface: a plugin
			 * overrides any key it disagrees with (spec V-5). One string system, not two.
			 *
			 * Every value is coerced to a string — `array_map( 'strval', ... )` — before it
			 * reaches the customer-facing map config, and a non-array return is discarded
			 * entirely in favour of the framework's own strings above. NOT a `(array)`
			 * cast: that turns a scalar return into a one-element list keyed `0`, so the
			 * map would render with every label it asks for missing — a broken panel for
			 * the customer, and nothing in the log. The mirrored `woodev_location_i18n`
			 * filter ({@see \Woodev\Framework\Shipping\Checkout\Checkout_Config::location_i18n_strings()})
			 * still has the `(array)` shape and the same defect.
			 *
			 * @since 2.0.2 introduced; also since 2.0.2, a non-array return is discarded
			 *              and every value is coerced to a string instead of being handed
			 *              to the customer-facing map as-is.
			 *
			 * @param array<string, string> $strings   The framework's default strings.
			 * @param string                $plugin_id The plugin the map belongs to.
			 */
			$filtered_strings = apply_filters( 'woodev_pickup_map_i18n', $strings, $this->plugin_id );

			$strings = is_array( $filtered_strings ) ? array_map( 'strval', $filtered_strings ) : $strings;

			/**
			 * Filters whether the pickup map offers an address search (Task 18, spec V-6).
			 *
			 * @since 2.0.2
			 *
			 * @param bool   $search_enabled the plugin's own constructor-supplied default.
			 * @param string $plugin_id      The plugin the map belongs to.
			 */
			$search_enabled = (bool) apply_filters(
				'woodev_pickup_map_search_enabled',
				$this->search_enabled,
				$this->plugin_id
			);

			/**
			 * Caps how many points the browser accumulates across viewport listings (#234).
			 *
			 * `0` — the default — means UNLIMITED, which is measured-safe: with the pool at
			 * 20 000 points a full redraw costs 334 ms against a listing that takes 6-13 s to
			 * arrive, and the one superlinear operation in the map provider is reached only by
			 * the `bulk` strategy. A realistic session over a whole region pools ~1 300 points.
			 *
			 * The knob exists because point DENSITY is domain knowledge, not framework
			 * knowledge: a carrier far denser than Russian Post can bound the pool here
			 * without any redesign. Ignored entirely by `strategy: 'bulk'`, which never
			 * accumulates.
			 *
			 * @since 2.0.2
			 *
			 * @param int    $max       0 for unlimited; a positive point count to bound the pool.
			 * @param string $plugin_id the plugin the map belongs to.
			 */
			$max_accumulated = apply_filters(
				'woodev_pickup_max_accumulated_points',
				0,
				$this->plugin_id
			);

			// NON-NUMERIC RETURNS FALL BACK TO UNLIMITED RATHER THAN BEING CAST (adversarial
			// review, 09.08.2026). A bare `(int)` cast turns a non-empty ARRAY into `1` — so a
			// filter that mistakenly returns its whole settings structure (`[ 'max' => 500 ]`,
			// an easy slip) would bound the pool to a SINGLE point and silently reinstate the
			// defect #234 exists to fix, in its worst form. `is_numeric()` first means every
			// such mistake lands on `0` (unlimited, the shipped default) instead: a filter
			// nobody wrote correctly should change nothing, never impose a hostile bound.
			$max_accumulated = is_numeric( $max_accumulated ) ? (int) $max_accumulated : 0;

			// A negative bound is meaningless and must not reach the browser as one — it
			// would read as "keep nothing", silently reinstating the same defect.
			$max_accumulated = max( 0, $max_accumulated );

			$map_config = $this->map_provider->get_js_config( [ 'plugin_id' => $this->plugin_id ] );

			/**
			 * Filters the unit SYSTEM (metric/imperial) the distance-to-pickup-point label
			 * uses, alongside the unit WORDS above (issue #646).
			 *
			 * Computed from the REGION half of the SAME resolved map `lang` the provider
			 * above already rendered with ({@see $map_config}), never re-resolved from
			 * `get_locale()` a second time here: {@see \Woodev\Framework\Shipping\Map\Yandex_Map_Provider::resolve_lang()}
			 * restricts `lang` to the set ymaps itself accepts, so re-deriving it
			 * independently could disagree with what the map already shows and put two
			 * measurement systems on one screen — exactly what `pickup-geo.js`'s own
			 * `formatDistance()` docblock warns against. A provider that never resolves a
			 * `lang` at all (e.g. `Embedded_Map_Provider`) leaves `$map_config['lang']`
			 * unset, which resolves to `'metric'` below — the same default the browser
			 * itself computed before this flag existed.
			 *
			 * Deliberately NOT driven by `woocommerce_dimension_unit`/`woocommerce_weight_unit`:
			 * those describe the merchant's PRODUCT CATALOGUE units, not a reading for the
			 * shopper. A Russian store that happens to enter product dimensions in inches
			 * must not show miles to a Russian shopper, and a store that enters them in
			 * centimetres must still be able to show miles to a US shopper.
			 *
			 * A return outside `'metric'`/`'imperial'` is discarded in favour of the
			 * framework's own computed default — the same discipline as the
			 * `woodev_pickup_map_i18n` guard above, NOT a cast: a `(string)` cast of a
			 * garbage return (e.g. an array) would not reliably produce one of the two
			 * valid values either, so the return is validated, not coerced.
			 *
			 * @since 2.0.2
			 *
			 * @param string $unit_system 'metric' or 'imperial' — the framework's own default.
			 * @param string $plugin_id   The plugin the map belongs to.
			 */
			$map_lang             = (string) ( $map_config['lang'] ?? '' );
			$map_region           = strtoupper( explode( '_', $map_lang )[1] ?? '' );
			$default_unit_system  = 'US' === $map_region ? 'imperial' : 'metric';
			$filtered_unit_system = apply_filters(
				'woodev_pickup_distance_unit_system',
				$default_unit_system,
				$this->plugin_id
			);
			$distance_unit_system = in_array( $filtered_unit_system, [ 'metric', 'imperial' ], true )
				? $filtered_unit_system
				: $default_unit_system;

			$config = [
				'fieldId'              => $this->field_id,
				'debug'                => $this->plugin ? $this->plugin->is_debug_enabled() : false,

				// Names the owning plugin in the `woodev_pickup_error` event, so the error reporter
				// (#1081) can attribute it; the browser has no other way to know.
				'pluginId'             => $this->error_reporting_plugin_id(),
				'strategy'             => $this->source->get_strategy(),
				'maxAccumulatedPoints' => $max_accumulated,
				'provider'             => $this->map_provider->get_id(),
				'restRoot'             => $this->rest_root(),
				'nonce'                => wp_create_nonce( 'wp_rest' ),

				// The DOM id of the refreshable nonce node (issue #157) — `nonce` above is
				// only ever the PAGE-LOAD value and cannot be refreshed in place; see
				// self::print_nonce_node() for why. Emitted so the browser knows what to
				// look for; the read itself is a later task.
				'nonceNodeId' => $this->nonce_node_id(),

				'i18n'     => $strings,

				// The chosen point's address, for the checkout trigger to show alongside its
				// label (issue #274 item 2) — resolved through the SAME session-backed map
				// {@see self::restore_selection()} reads the point id from; see
				// {@see self::resolve_chosen_address()}. `''` when nothing is remembered, no
				// selection scope is wired, or the stored entry predates this feature — the
				// mount script degrades to the label alone in every one of those cases.
				'chosenAddress' => $with_visitor_state ? $this->resolve_chosen_address() : '',

				// Every locality this customer has a remembered point for, keyed by the SAME
				// locality key {@see Provider_Selection_Scope::current_locality()} files them
				// under (issue #349). `chosenAddress` above answers "what is applied right now";
				// this answers "what would be applied if the customer went back to locality X",
				// which is the question the browser could not previously ask at all — it dropped
				// the applied selection on a locality change and had no way to restore it
				// without a full page render, even though #176's agreed behaviour (stated on
				// `pickup-mount.js`'s own `handleLocalityChanged()`) is that returning restores.
				// Empty when no scope is wired or nothing is remembered.
				'selections' => $with_visitor_state ? $this->resolve_remembered_selections() : [],

				'defaultLocation' => $this->default_location,
				'pointIcons'      => $this->normalized_point_icons(),

				// Sidebar list / point card glyph overrides (issue #195) — deliberately a
				// SEPARATE map from `pointIcons` above: that one drives the map's own marker
				// pins, this one drives the list row and card chip, and the two surfaces are
				// no longer the same picture (see {@see self::normalized_point_glyphs()}).
				'pointGlyphs' => $this->normalized_point_glyphs(),

				'mapConfig'      => $map_config,

				// Top level, NOT inside `mapConfig`: the sidebar/card distance labels
				// (issue #646) live outside the map itself, same reasoning as
				// `accentColor` below. See `$distance_unit_system` above for how this is
				// derived and the filter that overrides it.
				'distanceUnitSystem' => $distance_unit_system,

				// `enabled` reads the store's own `pickup_replace_address` setting (Task 8,
				// issue #362, design S7) — no longer a constructor argument; see
				// {@see Pickup_Map_Settings} for why this is a STORE decision, never a
				// per-carrier one.
				'replaceAddress' => [
					'enabled'     => (bool) Pickup_Map_Settings::current()->get_value( 'pickup_replace_address' ),
					'billingOnly' => (bool) wc_ship_to_billing_address_only(),
				],

				// What happens AFTER the server confirms a selection — the fallback half of
				// the contract only. The select route's own response may carry `close` and
				// `refreshCheckout` per selection (see Selection_Result), and the browser
				// reads `response.close ?? config.selection.close`: `??`, never `||`, because
				// an explicit `false` from the domain must WIN over a `true` default here,
				// and `||` would silently discard it. A flag the domain says nothing about
				// falls back to these values.
				//
				// `close` reads the store's own `pickup_close_on_select` setting (Task 8,
				// issue #362, design S7) — no longer a constructor argument, for the same
				// reason `replaceAddress.enabled` above changed. `refreshCheckout` stays
				// `self::$refresh_checkout`, a carrier decision — see that property's own
				// docblock for why the two were NOT converted together.
				'selection' => [
					'close'           => (bool) Pickup_Map_Settings::current()->get_value( 'pickup_close_on_select' ),
					'refreshCheckout' => (bool) $this->refresh_checkout,
				],

				// Top level, NOT inside `mapConfig`: the checkout trigger button lives
				// outside the modal entirely and needs this too (spec D-15).
				//
				// `accentFillColor`/`accentContrastColor` (issue #203) split the brand
				// colour from the surface a filled CTA/badge/chip draws text ON — see
				// self::resolve_accent_fill_color()'s own docblock for why the derivation
				// runs HERE, server-side, and is never mirrored in JS.
				'accentColor'         => $this->resolve_accent_color(),
				'accentFillColor'     => $this->resolve_accent_fill_color(),
				'accentContrastColor' => $this->resolve_accent_contrast_color(),

				// The theme's own button class for the checkout trigger (issue #379), so the
				// button takes its SHAPE from the site while keeping the accent colour above.
				// `''` on a classic theme. See self::resolve_theme_button_class().
				'themeButtonClass'    => $this->resolve_theme_button_class(),

				// Consumed by the map provider's own address-search fit (Task 19, D-6) — see

				// The dialog sizes itself before any content exists (spec V-1); these two
				// values used to live only in CSS, on the MAP element, which is why the
				// modal opened as a header-tall strip until the map mounted.
				//
				// Raised 920 -> 1024 after the operator's live review: the sidebar takes a
				// fixed 320px out of this width whenever it is open, so at 920 the map was
				// left with under 600px and, in his words, "от карты почти ничего не
				// остаётся". The sidebar's width is fixed while the dialog's is not, so the
				// only way to give the map back usable area is to widen the dialog. 1024 is
				// his own suggested figure and still fits a 1280-wide viewport with margin
				// to spare; narrower viewports are unaffected, since the dialog goes
				// full-screen below its own breakpoint (see woodev-modal.css).
				'modal' => [
					'width'      => 1024,
					'bodyHeight' => 'min(80vh, 800px)',
				],

				// Top level, NOT inside `mapConfig`: see self::$search_enabled's own
				// docblock for why this is a handler property, not a Map_Provider method.
				'search' => $search_enabled,
			];

			// Task 15 (issue #159): omitted entirely when {@see self::$plugin} was never
			// wired — see {@see self::location_config_block()}'s own docblock for why an
			// ABSENT block (not merely an empty `key`) is what tells the browser to keep
			// falling back to its pre-existing DOM read.
			$location = $with_visitor_state ? $this->location_config_block() : null;

			if ( null !== $location ) {
				$config['location'] = $location;
			}

			return $config;
		}

		/**
		 * Gets the settings fields the active map provider needs, if any.
		 *
		 * A pass-through to {@see Map_Provider::get_settings_fields()}. It used to ALSO carry the
		 * framework's `pickup_accent_color` field (spec D-15); since issue #379 that field is
		 * owned by {@see Pickup_Map_Settings} and shown on the «Карта» tab by the framework
		 * itself, so a plugin no longer has to remember to merge it — and merging it again would
		 * only register a second, unread copy. A provider field named `pickup_accent_color` is
		 * therefore dropped here for the same reason: the store setting is the one the handler reads.
		 *
		 * Yandex's API key is likewise owned by Pickup_Map_Settings on the shared «Карта»
		 * section. A plugin need not register or merge a map_api_key field. Other providers
		 * may still contribute their own fields through this method.
		 *
		 * The provider's own descriptors are passed through UNMODIFIED — in the Woodev
		 * settings-API `register_setting()` args shape (`name`, `type`, `default`,
		 * `required`, `sensitive`, `description`), not the WooCommerce `form_fields` shape
		 * — so the caller merges it into the shipping integration's own settings as-is.
		 *
		 * @since 2.0.2
		 *
		 * @return array<string, array<string, mixed>> settings field definitions keyed by field id.
		 */
		public function get_settings_fields(): array {
			$fields = $this->map_provider->get_settings_fields();

			unset( $fields[ Pickup_Map_Settings::SETTING_ACCENT_COLOR ] );

			return $fields;
		}

		/**
		 * Re-checks a resolved point's constraints against the cart and payment method.
		 *
		 * Pure constraint check — delegates to {@see Constraint_Checker}, adding a
		 * WooCommerce error notice (which blocks placement) on failure. Does not itself
		 * fetch anything; see {@see self::validate_posted_point()} for the id-based entry
		 * point {@see self::handle_checkout_process()} actually calls.
		 *
		 * @since 2.0.2
		 *
		 * @param Pickup_Point $point          the resolved point to re-check.
		 * @param string       $payment_method the chosen WooCommerce payment method id.
		 * @param int          $cart_weight    current cart weight in GRAMS.
		 *
		 * @return bool true when the point is still selectable; false when checkout is blocked.
		 */
		public function validate_selected_point( Pickup_Point $point, string $payment_method, int $cart_weight ): bool {
			$verdict = Pickup_Selection_Service::check( $point, $payment_method, $cart_weight );

			if ( ! $verdict['allowed'] ) {
				$reason = null !== $verdict['reason'] ? $verdict['reason'] : self::default_blocked_message();
				$this->add_error( $reason );

				return false;
			}

			return true;
		}

		/**
		 * Resolves the posted point id via the {@see Point_Source} and re-checks it — the
		 * authoritative server-side backstop behind the client's UX-only verdict.
		 *
		 * Three outcomes:
		 * - The point is found → delegates to {@see self::validate_selected_point()}.
		 * - `null` → an AUTHORITATIVE negative (the carrier itself does not know this
		 *   point); blocks with a message asking the customer to choose again.
		 * - Any thrown `\Throwable` (a carrier `\Woodev_API_Exception`, but also a
		 *   `\TypeError`, a transport-library exception, or the plugin's own exception
		 *   type — see the class docblock) → NOT an identity failure; ALLOWS the order
		 *   through by default (filterable — see {@see self::evaluate_recheck_outage()})
		 *   and logs.
		 *
		 * @since 2.0.2
		 *
		 * @param string $point_id       the posted point id (the §8 field value).
		 * @param string $payment_method the chosen WooCommerce payment method id.
		 * @param int    $cart_weight    current cart weight in GRAMS.
		 *
		 * @return bool true when checkout may proceed; false when it is blocked.
		 */
		public function validate_posted_point( string $point_id, string $payment_method, int $cart_weight ): bool {
			try {
				// The re-check runs inside the checkout POST — the customer waits for it (#1017).
				$point = $this->fetch_point( $point_id, true );
			} catch ( \Throwable $e ) {
				return $this->evaluate_recheck_outage( $e, $point_id );
			}

			if ( null === $point ) {
				$this->add_error( self::point_unavailable_message() );

				return false;
			}

			return $this->validate_selected_point( $point, $payment_method, $cart_weight );
		}

		/**
		 * Confirms a Store API choice through the classic domain pipeline.
		 *
		 * @since 2.0.2
		 * @param string $point_id Requested point identity, never client point data.
		 * @param string $rate_id Current full server rate id.
		 * @param string $payment_method Available server gateway id.
		 * @param string $address_key Server destination fingerprint.
		 * @return array<string, mixed> Classic verdict and advice.
		 * @throws \RuntimeException When the point is unavailable or outside the active scope.
		 */
		public function confirm_store_api_selection( string $point_id, string $rate_id, string $payment_method, string $address_key ): array {
			$selection = $this->prepare_store_api_selection( $point_id, $rate_id, $payment_method, $address_key );
			if ( $selection['result']['allowed'] ) {
				$this->persist_store_api_selection( $selection );
			}
			return $selection['result'];
		}

		/**
		 * Evaluates a Store API command without announcing or remembering it.
		 *
		 * @since 2.0.2
		 * @param string $point_id Requested point identity.
		 * @param string $rate_id Full server rate id.
		 * @param string $payment_method Available gateway id.
		 * @param string $address_key Server destination fingerprint.
		 * @return array<string, mixed> Prepared point, verdict and server context.
		 * @throws \RuntimeException When the point is unavailable or outside the active scope.
		 */
		public function prepare_store_api_selection( string $point_id, string $rate_id, string $payment_method, string $address_key ): array {
			$pair = $this->selection_pair_for_method( explode( ':', $rate_id )[0] );
			$point = $this->fetch_point( $point_id, true );
			if ( null === $point || ! $this->point_matches_pair( $point, $pair ) ) {
				throw new \RuntimeException( self::point_unavailable_message() );
			}
			$effective = $point;
			$result = Pickup_Selection_Service::confirm(
				$point,
				[
					'field_id' => $this->field_id,
					'method_id' => explode( ':', $rate_id )[0],
					'payment_method' => $payment_method,
					'cart_weight' => $this->current_cart_weight_grams(),
				],
				function ( Pickup_Point $confirmed ) use ( &$effective, $pair ): bool {
					$effective = $confirmed;
					return $this->point_matches_pair( $confirmed, $pair );
				},
				false
			);
			return [
				'point' => $effective,
				'result' => $result,
				'context' => [
					'field_id' => $this->field_id,
					'method_id' => explode( ':', $rate_id )[0],
					'payment_method' => $payment_method,
					'cart_weight' => $this->current_cart_weight_grams(),
				],
				'rate_id' => $rate_id,
				'address_key' => $address_key,
				'locality' => $pair['locality'],
			];
		}

		/**
		 * What the Store API adapter may tell the shopper about a failed
		 * {@see self::prepare_store_api_selection()}, or `''` for its own «choose a point» refusal.
		 *
		 * @since 2.1.39
		 *
		 * @param \Throwable $exception What the preparation threw.
		 *
		 * @return string Plain text, never the exception's own.
		 */
		public function store_api_failure_message( \Throwable $exception ): string {
			if ( ! $exception instanceof \Woodev_API_Exception ) {
				return '';
			}

			return Pickup_Selection_Service::unavailable_message( $exception, $this->plugin_id );
		}

		/**
		 * Announces and remembers a previously allowed Store API command.
		 *
		 * @since 2.0.2
		 * @param array<string, mixed> $prepared Server-prepared selection.
		 * @return void
		 */
		public function persist_store_api_selection( array $prepared ): void {
			if ( ! $prepared['result']['allowed'] ) {
				return;
			}
			Pickup_Selection_Service::announce( $prepared['point'], $prepared['context'] );
			$selection = $this->selection();
			if ( null !== $selection ) {
				$data = $prepared['point']->to_array();
				$selection->remember_confirmation(
					$prepared['locality'],
					$data['type']['code'],
					[
						'plugin_id' => $this->plugin_id,
						'field_id' => $this->field_id,
						'point_id' => $prepared['point']->get_id(),
						'locality' => $prepared['locality'],
						'rate_id' => $prepared['rate_id'],
						'address_key' => $prepared['address_key'],
						// The destination fields this confirmation moved to the point's address, if any.
						'destination' => (array) ( $prepared['destination'] ?? [] ),
						'summary' => $data['short_address'],
						'selection' => $prepared['result'],
					]
				);
			}
		}

		/**
		 * The destination fields an allowed Store API selection replaces with the point's own
		 * (SP-11 C-2b, #1089) — the store's `pickup_replace_address` policy, which the classic
		 * checkout applies in the browser (`pickup-mount.js`: `applyAddressReplacement()`).
		 *
		 * Only the STREET LINE and the POSTCODE, and only values the point actually has: a
		 * point without a postcode must not blank a required field of the native address.
		 * (The one postcode such a point does clear is a previous point's — decided by the
		 * adapter, which keeps the record of who wrote it: {@see Store_Api_Pickup::adopted_postcode()}, #1113.)
		 * The city is never replaced here. On the block checkout it is the customer's own
		 * confirmed locality — the Location layer treats a record the native city no longer
		 * names as stale ({@see \Woodev\Framework\Shipping\Location\Location_Service}, rule (c)),
		 * and the selection scope addresses the remembered point by it — so the point's own
		 * spelling there would drop the very confirmation it belongs to. The classic checkout
		 * holds the city back under the same guard (issue #961).
		 *
		 * @internal
		 *
		 * @since 2.0.2
		 *
		 * @param array<string, mixed> $prepared Server-prepared selection ({@see self::prepare_store_api_selection()}).
		 *
		 * @return array<string, string> `address_1` and/or `postcode`; empty when the policy is off.
		 */
		public function store_api_replacement_address( array $prepared ): array {
			if ( ! $prepared['result']['allowed'] || ! $this->replaces_address() ) {
				return [];
			}

			return array_filter(
				[
					'address_1' => trim( $prepared['point']->get_address_line() ),
					'postcode'  => trim( $prepared['point']->get_postal_code() ),
				],
				static fn( string $value ): bool => '' !== $value
			);
		}

		/**
		 * The store's `pickup_replace_address` setting. `protected` as a test seam.
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		protected function replaces_address(): bool {
			return (bool) Pickup_Map_Settings::current()->get_value( 'pickup_replace_address' );
		}

		/**
		 * Reads only a confirmation matching the current rate and destination.
		 *
		 * @since 2.0.2
		 * @param string $rate_id Full server rate id.
		 * @param string $address_key Server destination fingerprint.
		 * @return array<string, mixed>|null
		 */
		public function store_api_confirmation( string $rate_id, string $address_key ): ?array {
			$selected = $this->get_selected_point_for_method( explode( ':', $rate_id )[0] );
			$selection = $this->selection();
			if ( null === $selected || null === $selection || '' === $selected['point_id'] ) {
				return null;
			}
			$snapshot = $selection->recall_confirmation( $selected['locality'], $selected['point_id'] );
			if ( null !== $snapshot && ( $snapshot['rate_id'] !== $rate_id || $snapshot['address_key'] !== $address_key ) ) {
				return null;
			}
			return $snapshot;
		}

		/**
		 * Reads the active session confirmation, or restores a valid confirmation from this
		 * session's reusable failed/pending order after WooCommerce clears the selection on payment.
		 *
		 * @since 2.0.2
		 * @param string $rate_id Full server rate id.
		 * @param string $address_key Server destination fingerprint.
		 * @param bool   $allow_retry_fallback Whether current cart checks allow an order fallback.
		 * @return array<string, mixed>|null
		 */
		public function store_api_cart_confirmation( string $rate_id, string $address_key, bool $allow_retry_fallback ): ?array {
			$selected = $this->get_selected_point_for_method( explode( ':', $rate_id )[0] );
			if ( null !== $selected && '' !== $selected['point_id'] ) {
				// A present session choice owns the answer, including when it is stale and therefore
				// hidden. Never replace it with a retry order's older point.
				return $this->store_api_confirmation( $rate_id, $address_key );
			}
			if ( ! $allow_retry_fallback ) {
				return null;
			}
			if ( ! $this->owns_store_api_rate( $rate_id ) ) {
				return null;
			}

			$order = $this->store_api_draft_order();
			if ( null === $order ) {
				return null;
			}
			/** @var \WC_Order_Item_Shipping[] $lines */
			$lines = array_values( $order->get_items( 'shipping' ) );
			/** @var \WC_Order_Item_Shipping|null $line */
			$line  = $lines[0] ?? null;
			$parts = explode( ':', $rate_id );
			if ( null === $line || (string) $line->get_method_id() !== (string) ( $parts[0] ?? '' )
				|| (int) $line->get_instance_id() !== (int) ( $parts[1] ?? 0 )
				|| Store_Api_Pickup::address_key( $order->get_address( 'shipping' ) ) !== $address_key ) {
				return null;
			}

			// The bare order meta id is not proof: C-3's placed confirmation binds it to the full
			// rate and destination, and the helper also verifies the point is still on this order.
			return $this->store_api_placed_confirmation( $order, $rate_id, $address_key );
		}

		/**
		 * Invalidates a changed confirmation on checkout mutation paths only.
		 *
		 * @since 2.0.2
		 * @param string         $rate_id Full server rate id.
		 * @param string         $address_key Server destination fingerprint.
		 * @param \WC_Order|null $order Session draft, when available.
		 * @return void
		 */
		public function reconcile_store_api_selection( string $rate_id, string $address_key, ?\WC_Order $order = null ): void {
			$selected = $this->get_selected_point_for_method( explode( ':', $rate_id )[0] );
			$selection = $this->selection();
			if ( null === $selected || null === $selection || '' === $selected['point_id'] ) {
				return;
			}
			$snapshot = $selection->recall_confirmation( $selected['locality'], $selected['point_id'] );
			if ( null !== $snapshot && ( $snapshot['rate_id'] !== $rate_id || $snapshot['address_key'] !== $address_key ) ) {
				$this->clear_store_api_selection( $rate_id, $order );
			}
		}

		/**
		 * Clears this handler's active point, without clearing another carrier's memory.
		 *
		 * @since 2.0.2
		 * @param string         $rate_id Full selected rate id.
		 * @param \WC_Order|null $order Existing draft on the order-backed reconciliation path.
		 * @return void
		 */
		public function clear_store_api_selection( string $rate_id, ?\WC_Order $order = null ): void {
			$pair = $this->selection_pair_for_method( explode( ':', $rate_id )[0] );
			$selection = $this->selection();
			if ( null !== $pair && null !== $selection ) {
				$selection->forget( $pair['locality'], $pair['type'] );
			}
			// A reused pending/failed draft may still carry the point the existing writer saved.
			// Clearing must not let a later request resurrect that persisted selection.
			$order = $order ?? $this->store_api_draft_order();
			if ( null !== $order && null !== $pair ) {
				$this->forget_order_point( $order );
			}
		}

		/**
		 * Drops the previous payment attempt's point from the session's reusable order once the
		 * order no longer stands where that point was confirmed (SP-11 C-3, #1090).
		 *
		 * WooCommerce reuses a pending/failed order for a retry and rewrites its shipping line and
		 * address from the cart. The session's memory is empty by then, so nothing else notices
		 * that the point the first attempt stored now sits on
		 *
		 * - another carrier's rate, or a courier rate — this handler no longer owns the method; or
		 * - another INSTANCE of this handler's own method, or another destination — the handler
		 *   still owns the method, and only the confirmation the order was placed with tells
		 *   ({@see self::store_api_placed_confirmation()}).
		 *
		 * Like a live confirmation that a checkout mutation finds moved
		 * ({@see self::reconcile_store_api_selection()}), the point is dropped for good: going
		 * back to the first rate or address does not bring it back, a new confirmation does.
		 *
		 * A handler without a {@see Selection_Scope} takes no part in the Store API transport — it
		 * owns no rate at all — so what an order carries for it is not judged here.
		 *
		 * @internal
		 *
		 * @since 2.0.2
		 * @param \WC_Order $order The session's draft or retry order, already synced from the cart.
		 * @param string    $rate_id Full server rate id of the cart the order was synced from.
		 * @param string    $address_key Server destination fingerprint of that cart.
		 * @return void
		 */
		public function drop_unowned_store_api_point( \WC_Order $order, string $rate_id, string $address_key ): void {
			if ( null === $this->selection_scope ) {
				return;
			}
			if ( $this->owns_store_api_rate( self::order_shipping_method( $order ) )
				&& ( '' === $this->persisted_point_id( $order ) || null !== $this->store_api_placed_confirmation( $order, $rate_id, $address_key ) ) ) {
				return;
			}
			$this->forget_order_point( $order );
		}

		/**
		 * The confirmation the session's retry order was placed with — while the order still
		 * carries that point and still stands on the full rate, the destination and the locality
		 * it was confirmed for — or null (SP-11 C-3, #1090).
		 *
		 * This, never the bare point id on the order, is what a payment retry is accepted on:
		 * the id survives a street edit and a switch to another instance of the same method,
		 * and neither is the delivery the customer confirmed the point for.
		 *
		 * @internal
		 *
		 * @since 2.0.2
		 * @param \WC_Order $order The session's retry order.
		 * @param string    $rate_id Full server rate id.
		 * @param string    $address_key Server destination fingerprint.
		 * @return array<string, mixed>|null
		 */
		public function store_api_placed_confirmation( \WC_Order $order, string $rate_id, string $address_key ): ?array {
			$selection = $this->selection();
			$pair      = $this->selection_pair_for_method( explode( ':', $rate_id )[0] );
			$placed    = null !== $selection ? $selection->recall_placed( (int) $order->get_id() ) : null;
			$point_id  = $this->persisted_point_id( $order );
			if ( null === $placed || null === $pair || '' === $point_id ) {
				return null;
			}
			$current = [
				'point_id' => $point_id,
				'locality' => $pair['locality'],
				'rate_id' => $rate_id,
				'address_key' => $address_key,
			];
			foreach ( $current as $key => $value ) {
				if ( ( $placed[ $key ] ?? null ) !== $value ) {
					return null;
				}
			}
			return $placed;
		}

		/**
		 * Removes the point a previous payment attempt stored on the session's reusable order —
		 * the field's id, the full point and the confirmation kept for a retry — and writes
		 * nothing when the order carries none of them.
		 *
		 * @since 2.0.2
		 * @param \WC_Order $order The session's draft or retry order.
		 * @return void
		 */
		private function forget_order_point( \WC_Order $order ): void {
			if ( '' !== $this->persisted_point_id( $order ) ) {
				\Woodev_Order_Compatibility::delete_order_meta( $order, $this->field_id );
			}
			if ( null !== $this->order_handler && null !== $this->point_field_logical
				&& ! empty( $this->order_handler->get( $order, $this->point_field_logical ) ) ) {
				$this->order_handler->set( $order, $this->point_field_logical, '' );
			}
			$selection = $this->selection();
			if ( null !== $selection ) {
				$selection->forget_placed( (int) $order->get_id() );
			}
		}

		/**
		 * The point id the checkout field layer stored on an order, or `''`.
		 *
		 * @since 2.0.2
		 * @param \WC_Order $order Order to read.
		 * @return string
		 */
		private function persisted_point_id( \WC_Order $order ): string {
			$value = \Woodev_Order_Compatibility::get_order_meta( $order, $this->field_id );
			return is_scalar( $value ) ? (string) $value : '';
		}

		/**
		 * Reads only the reusable draft belonging to this customer session.
		 *
		 * The session keeps the id of a pending/failed order after the cart has moved on from it.
		 * WooCommerce no longer reuses such an order (`DraftOrderTrait::is_valid_draft_order()`,
		 * read from 11.1) — it is an existing order, payable from My Account — so it is not this
		 * cart's draft here either, and no cart request may clear its point.
		 *
		 * @since 2.0.2
		 * @return \WC_Order|null
		 */
		protected function store_api_draft_order(): ?\WC_Order {
			if ( ! function_exists( 'WC' ) || ! WC()->session || ! function_exists( 'wc_get_order' ) ) {
				return null;
			}
			$draft_id = (int) WC()->session->get( 'store_api_draft_order', 0 );
			$draft = $draft_id > 0 ? wc_get_order( $draft_id ) : null;
			if ( ! $draft instanceof \WC_Order ) {
				return null;
			}
			if ( $draft->has_status( 'checkout-draft' ) ) {
				return $draft;
			}
			$cart = WC()->cart;
			return $cart && $draft->needs_payment() && $draft->has_cart_hash( $cart->get_cart_hash() ) ? $draft : null;
		}

		/**
		 * Checks ownership without accepting carrier identity supplied by a client.
		 *
		 * @since 2.0.2
		 * @param string $rate_id Full server rate id.
		 * @return bool
		 */
		public function owns_store_api_rate( string $rate_id ): bool {
			return null !== $this->selection_pair_for_method( explode( ':', $rate_id )[0] );
		}

		/**
		 * Whether the cart holds a RESOLVED locality for the Store API rate — the one thing a pickup
		 * confirmation cannot be made without (issue #1110).
		 *
		 * {@see self::point_matches_pair()} refuses every point while the scope's locality is `''`,
		 * and the scope answers `''` whenever the customer has not picked a settlement — a hand-typed
		 * city the chooser never resolved included, because the Store API gate refuses a saved record
		 * the native city no longer names ({@see \Woodev\Framework\Shipping\Location\Location_Service::get_customer_record()}).
		 * A store's default locality is a resolved one: an EMPTY city is served by it, a typed,
		 * unresolved city is not. The caller uses this to say what to do about it instead of the
		 * generic «choose a pickup point».
		 *
		 * @since 2.0.2
		 *
		 * @param string $rate_id Full server rate id.
		 *
		 * @return bool `false` when no scope is wired, the rate carries no pickup type, or the locality is `''`.
		 */
		public function has_store_api_locality( string $rate_id ): bool {
			$pair = $this->selection_pair_for_method( explode( ':', $rate_id )[0] );

			return null !== $pair && '' !== $pair['locality'];
		}

		/**
		 * Whether this handler was built with a {@see Selection_Scope} — the one thing the Store API
		 * pickup transport cannot work without (issue #1100).
		 *
		 * @internal
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		public function has_selection_scope(): bool {
			return null !== $this->selection_scope;
		}

		/**
		 * Reports, once per plugin, a handler registered without a {@see Selection_Scope} (issue #1100).
		 *
		 * WHY NO DEFAULT SCOPE: a scope owns the session key (an installed-site data contract the
		 * framework must never coin — gotcha `session-key-vs-order-meta-prefix`), the locality
		 * meaning and the method→type map, and the handler knows none of them: it holds a plugin id
		 * and a field id, not its carrier's method ids ({@see Checkout_Config::pickup_method_ids()}
		 * spans every active plugin). A scope invented here would also start persisting selections
		 * on a classic checkout that persists nothing today. So the wiring fault is made loud
		 * instead: `_doing_it_wrong()` for the developer, an admin notice for the merchant, and
		 * {@see Store_Api_Pickup::validate_order()} refuses the order with a customer-facing message.
		 *
		 * @since 2.0.2
		 *
		 * @return void
		 */
		private function report_missing_selection_scope(): void {
			if ( ! empty( self::$missing_scope_reported[ $this->plugin_id ] ) ) {
				return;
			}

			self::$missing_scope_reported[ $this->plugin_id ] = true;

			_doing_it_wrong(
				'Woodev\\Framework\\Shipping\\Pickup\\Pickup_Handler',
				sprintf(
					'Pickup_Handler for plugin "%s" was constructed without a Selection_Scope (constructor argument 13, issue #1100). The block checkout cannot offer a pickup point for this carrier: its pickup rate still requires one, so an order cannot be placed there. Pass a Selection_Scope whose type_for_method() names the carrier\'s pickup methods.',
					$this->plugin_id
				),
				'2.0.2'
			);

			add_action( 'admin_notices', [ $this, 'render_missing_selection_scope_notice' ] );
		}

		public function render_missing_selection_scope_notice(): void {
			// Only a store that actually runs the block checkout is affected: without a scope the
			// classic checkout still works (it simply remembers no selection), so a classic-only
			// store gets the developer signal (_doing_it_wrong) and no merchant alarm.
			if ( ! current_user_can( 'manage_woocommerce' ) || ! $this->checkout_uses_blocks() ) {
				return;
			}

			$name = null !== $this->plugin ? (string) $this->plugin->get_plugin_name() : $this->plugin_id;

			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: shipping plugin name */
						__( '%s: pickup delivery is not available in the block checkout because the plugin is misconfigured (no pickup selection scope). Customers cannot place an order with this pickup method there. Please contact the plugin developer.', 'woodev-plugin-framework' ),
						$name
					)
				)
			);
		}

		/**
		 * Whether the store's checkout page renders the Checkout block (issue #1100) — a seam so tests
		 * need not stand up WooCommerce's block utilities.
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		protected function checkout_uses_blocks(): bool {
			return class_exists( '\\Woodev_Blocks_Handler' ) && \Woodev_Blocks_Handler::is_checkout_block_in_use();
		}

		/**
		 * What the Checkout block's pickup button needs to find this field (SP-11 C-2b, #1089): the
		 * two keys the Store API transport addresses it by, and the name of the JS global
		 * {@see self::enqueue_assets()} localizes its picker config under.
		 *
		 * `pluginId` here is {@see self::$plugin_id} — the transport key — and deliberately NOT the
		 * picker config's own `pluginId`, which names the plugin for the error reporter and may
		 * differ ({@see self::error_reporting_plugin_id()}).
		 *
		 * @internal
		 *
		 * @since 2.0.2
		 *
		 * @return array{pluginId: string, fieldId: string, configKey: string}
		 */
		public function blocks_descriptor(): array {
			return [
				'pluginId'  => $this->plugin_id,
				'fieldId'   => $this->field_id,
				'configKey' => 'woodev_pickup_config_' . $this->config_object_suffix(),
			];
		}

		/**
		 * Re-checks a session or persisted retry point without writing or clearing it.
		 *
		 * @since 2.0.2
		 * @param string $point_id Authoritative session/order point id.
		 * @param string $rate_id Current full rate id.
		 * @param string $payment_method Order gateway id.
		 * @return string[] Customer-safe errors.
		 */
		public function store_api_point_errors( string $point_id, string $rate_id, string $payment_method ): array {
			try {
				$point = $this->fetch_point( $point_id, true );
			} catch ( \Throwable $exception ) {
				// Preserve the existing filtered refinement-outage policy on both transports.
				return $this->evaluate_recheck_outage( $exception, $point_id ) ? [] : [ self::outage_blocked_message() ];
			}
			if ( null === $point || ! $this->point_matches_pair( $point, $this->selection_pair_for_method( explode( ':', $rate_id )[0] ) ) ) {
				return [ self::point_unavailable_message() ];
			}
			$verdict = Pickup_Selection_Service::check( $point, $payment_method, $this->current_cart_weight_grams() );
			return $verdict['allowed'] ? [] : [ $verdict['reason'] ?? self::default_blocked_message() ];
		}

		/**
		 * Checks carrier locality and point type against the active domain scope.
		 *
		 * @since 2.0.2
		 * @param Pickup_Point               $point Authoritative carrier point.
		 * @param array<string, string>|null $pair Active locality/type pair.
		 * @return bool
		 */
		private function point_matches_pair( Pickup_Point $point, ?array $pair ): bool {
			if ( null === $pair || null === $this->selection_scope || '' === $pair['locality'] ) {
				return false;
			}
			$data = $point->to_array();
			return $this->selection_scope->locality_for_point( $point ) === $pair['locality']
				&& ( Selection_Scope::TYPE_ANY === $pair['type'] || $pair['type'] === $data['type']['code'] );
		}

		/**
		 * Fetches a point via the {@see Point_Source}, memoized per instance by point id.
		 *
		 * `woocommerce_after_checkout_validation` and `woocommerce_checkout_order_processed` both
		 * fire inside the SAME `WC_Checkout::process_checkout()` call against the SAME
		 * `$_POST`, and both need the same point — without memoization that is two carrier
		 * round-trips on the most latency-sensitive request in the store, the second one
		 * AFTER the order already exists (delaying the thank-you redirect for an order
		 * already placed). Safe because a `Pickup_Handler` instance is built once per
		 * request; a repeat lookup for the SAME id re-throws the SAME failure rather than
		 * calling the carrier again.
		 *
		 * @since 2.0.2
		 *
		 * @since 2.0.2 Card #1017: `$at_checkout` — a lookup made inside a checkout request gets
		 *              the checkout budget instead of the `reference` timeout (the admin order
		 *              editor, which persists a point too, keeps the longer one). The budget is
		 *              the FIRST lookup's: a memoized point or failure is reused as is.
		 * @since 2.0.8 Card #1405: a checkout-request lookup is also a CONFIRMATION of the chosen
		 *              point ({@see \Woodev_API_Request_Purpose::is_confirmation()}); same timeout.
		 *
		 * @param string $point_id    the point id to fetch.
		 * @param bool   $at_checkout whether a customer is waiting for the lookup in a checkout request.
		 *
		 * @return Pickup_Point|null
		 *
		 * @throws \Throwable whatever {@see Point_Source::fetch_details()} threw on the
		 *                     first lookup for this id.
		 */
		private function fetch_point( string $point_id, bool $at_checkout ): ?Pickup_Point {
			if ( array_key_exists( $point_id, $this->fetch_failures ) ) {
				throw $this->fetch_failures[ $point_id ];
			}

			if ( array_key_exists( $point_id, $this->fetched_points ) ) {
				return $this->fetched_points[ $point_id ];
			}

			try {
				// The pickup-point lookup is a reference-data load (#954): the «reference» timeout, or the
				// checkout budget when a customer waits for it inside a checkout request (#1017). Every
				// checkout-request caller here re-checks or persists the point the customer CHOSE (no
				// handler path shows a card), so that lookup is also marked a confirmation (#1405).
				$point = $at_checkout
					? \Woodev_API_Request_Purpose::run_at_confirmation( fn() => $this->source->fetch_details( $point_id ) )
					: \Woodev_API_Request_Purpose::run_reference( false, fn() => $this->source->fetch_details( $point_id ) );
			} catch ( \Throwable $e ) {
				$this->fetch_failures[ $point_id ] = $e;

				throw $e;
			}

			$this->fetched_points[ $point_id ] = $point;

			return $point;
		}

		/**
		 * Evaluates whether an outage encountered while re-checking the posted point
		 * allows checkout to proceed.
		 *
		 * Not a hook callback despite the `\Throwable` parameter — named without the
		 * `handle_` prefix this project reserves for `add_action`/`add_filter` targets.
		 * Logs the real exception (never shown to the customer, see
		 * {@see self::log_carrier_failure()}) and applies the
		 * `woodev_shipping_pickup_recheck_outage_allows_checkout` filter, which defaults to
		 * ALLOW — see the class docblock for why an outage (or any other thrown failure)
		 * must not block checkout by default.
		 *
		 * @since 2.0.2
		 *
		 * @param \Throwable $e        the caught exception — a carrier outage or an
		 *                             unexpected error (see {@see self::log_carrier_failure()}).
		 * @param string     $point_id the point id that failed to resolve.
		 *
		 * @return bool true when checkout may proceed despite the failure; false when blocked.
		 */
		private function evaluate_recheck_outage( \Throwable $e, string $point_id ): bool {
			$this->log_carrier_failure( $e, 'checkout re-check' );

			/**
			 * Filters whether a carrier outage (or other unexpected failure) during the
			 * checkout re-check allows checkout to proceed.
			 *
			 * Defaults to `true`: the re-check is a refinement (COD + weight), not the
			 * identity gate §8 already guarantees, and blocking on a transient failure
			 * converts it into a lost order. A merchant who would rather block and resolve
			 * questionable points by hand can return `false`.
			 *
			 * @since 2.0.2
			 *
			 * @param bool       $allow     Whether checkout may proceed. Default true.
			 * @param \Throwable $exception The caught exception.
			 * @param string     $plugin_id The owning plugin id.
			 * @param string     $point_id  The point id that failed to resolve.
			 */
			$allow = (bool) apply_filters(
				'woodev_shipping_pickup_recheck_outage_allows_checkout',
				true,
				$e,
				$this->plugin_id,
				$point_id
			);

			if ( ! $allow ) {
				$this->add_error( self::outage_blocked_message() );
			}

			return $allow;
		}

		/**
		 * Wires the handler into WooCommerce checkout.
		 *
		 * Enqueues the picker's frontend assets on `wp_enqueue_scripts` (checkout page
		 * only), registers the `woodev/v1` pickup-points REST routes on `rest_api_init`
		 * (see {@see self::register_rest()} — closing the gap where a plugin wires this
		 * handler but forgets {@see Pickup_Controller}, and the map fetches 404 with no
		 * diagnostic), hooks the server-side re-check onto `woocommerce_after_checkout_validation`,
		 * and hooks full-point persistence onto `woocommerce_checkout_order_processed` —
		 * which fires AFTER the order is saved, matching
		 * {@see \Woodev\Framework\Shipping\Checkout\Checkout_Handler::register()}'s own
		 * reasoning for why persisting any earlier silently drops the meta on classic
		 * storage.
		 *
		 * The last pair is the REST-nonce refresh channel (issue #157): the footer node and
		 * the checkout fragment that replaces it — see {@see self::print_nonce_node()} for
		 * why the localized config's own nonce cannot be refreshed in place.
		 *
		 * Also hands a {@see Provider_Selection_Scope} the plugin's shared Location Provider
		 * façade when this handler was built with the plugin and the scope was not given one
		 * explicitly (#1036).
		 *
		 * Also wires pickup-selection persistence (issue #176), unconditionally: both
		 * callbacks self-guard on {@see self::$selection_scope} being null, so a plugin
		 * that has not wired one pays for two harmless hook registrations and nothing
		 * else. `woodev_shipping_pickup_point_selected` is the write side — see
		 * {@see self::remember_selection()} and
		 * {@see \Woodev\Framework\Shipping\Rest_Api\Pickup_Controller::handle_select_request()}
		 * for why that action, not the pre-existing
		 * `woodev_shipping_pickup_point_selection` filter, is the write seam.
		 * `woocommerce_checkout_get_value` is the restore side — see
		 * {@see self::restore_selection()}.
		 *
		 * The block checkout (Store API) fires none of the classic checkout hooks, so it gets
		 * its own two: {@see self::handle_store_api_order_processed()} on
		 * `woocommerce_store_api_checkout_order_processed` (priority 20, after every
		 * `Checkout_Handler`'s priority-10 callback) and
		 * {@see self::contribute_store_api_posted_data()} on the
		 * `woodev_shipping_store_api_posted_data` filter (issue #963).
		 *
		 * @since 2.0.2
		 *
		 * @return void
		 */
		public function register(): void {
			// #1036: the memoized default-locality lookup lives on the Location_Service
			// INSTANCE, and this handler already reads the plugin's own — so a provider-backed
			// scope shares it (an injected one is kept) rather than waiting on a second. No
			// plugin wired (see self::$plugin) → the scope keeps an instance of its own.
			if ( null !== $this->plugin && $this->selection_scope instanceof Provider_Selection_Scope ) {
				$this->selection_scope->adopt_location_service( $this->plugin->get_location_service() );
			}

			// #1100: without a scope the block checkout has no pickup transport at all — say so
			// loudly rather than leave the buyer a rate that demands a point and no way to choose one.
			if ( null === $this->selection_scope ) {
				$this->report_missing_selection_scope();
			}

			Store_Api_Pickup::add_handler( $this, $this->plugin_id, $this->field_id );

			// SP-11 C-2b (#1089): the Checkout block's pickup button. Fleet-wide and idempotent — one
			// integration publishes every handler's field (Pickup_Blocks' own docblock).
			\Woodev\Framework\Shipping\Checkout\Blocks\Pickup_Blocks::add_handler( $this, $this->plugin_id, $this->field_id );

			add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );
			add_action( 'rest_api_init', [ $this, 'register_rest' ] );
			add_action( 'woocommerce_after_checkout_validation', [ $this, 'handle_checkout_process' ] );
			add_action( 'woocommerce_checkout_order_processed', [ $this, 'handle_checkout_order_processed' ], 10, 3 );
			add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'handle_store_api_order_processed' ], 20 );
			add_filter( 'woodev_shipping_store_api_posted_data', [ $this, 'contribute_store_api_posted_data' ], 10, 2 );
			add_filter( 'woodev_shipping_checkout_posted_data', [ $this, 'contribute_checkout_posted_data' ] );
			add_action( 'wp_footer', [ $this, 'print_nonce_node' ] );
			add_filter( 'woocommerce_update_order_review_fragments', [ $this, 'inject_nonce_fragment' ] );
			add_action( 'woodev_shipping_pickup_point_selected', [ $this, 'remember_selection' ], 10, 2 );
			add_filter( 'woocommerce_checkout_get_value', [ $this, 'restore_selection' ], 10, 2 );

			// #1081: the error reporter exports a browser-sent field id only when a handler declared it.
			add_filter( 'woodev_error_reporting_pickup_fields', [ $this, 'declare_error_reporting_field' ] );
		}

		/**
		 * Adds this handler's `plugin_id` → `field_id` to the pickup fields the error reporter knows.
		 *
		 * The reporter takes a `woodev_pickup_error` from the browser, and a field id the browser sends is
		 * free text until the server recognises it — so only ids declared here are ever exported.
		 *
		 * @internal Filter callback for `woodev_error_reporting_pickup_fields`.
		 *
		 * @since 2.0.2
		 *
		 * @param mixed $fields Field ids declared so far, by plugin id.
		 * @return array<string,array<int,string>>
		 */
		public function declare_error_reporting_field( $fields ): array {
			$fields = is_array( $fields ) ? $fields : [];
			$plugin_id = $this->error_reporting_plugin_id();

			$declared = isset( $fields[ $plugin_id ] ) && is_array( $fields[ $plugin_id ] ) ? $fields[ $plugin_id ] : [];

			$declared[] = $this->field_id;

			$fields[ $plugin_id ] = array_values( array_unique( $declared ) );

			return $fields;
		}

		/**
		 * Gets the plugin id the error reporter uses to validate pickup events.
		 *
		 * The REST route and JS config global still use {@see self::$plugin_id}. The reporter
		 * validates `pluginId` against the loader registry, whose id belongs to the owning
		 * plugin; when no plugin was supplied, retain the handler id for standalone handlers.
		 *
		 * @since 2.0.2
		 *
		 * @return string
		 */
		private function error_reporting_plugin_id(): string {
			return null !== $this->plugin ? $this->plugin->get_id() : $this->plugin_id;
		}

		/**
		 * The DOM id of this handler's REST-nonce node (issue #157).
		 *
		 * Derived from the SAME suffix the JS config global uses
		 * ({@see self::config_object_suffix()}), so the node, the fragment key and the
		 * `nonceNodeId` config value can never drift apart, and two shipping plugins on one
		 * checkout page get two distinct nodes instead of fighting over one.
		 *
		 * @since 2.0.2
		 *
		 * @return string
		 */
		public function nonce_node_id(): string {
			return 'woodev-pickup-nonce-' . $this->config_object_suffix();
		}

		/**
		 * Prints the REST-nonce node into the footer (issue #157).
		 *
		 * WHY THIS EXISTS. `get_js_config()` emits `nonce` through
		 * {@see self::enqueue_assets()}'s `wp_localize_script()` call, which runs ONCE per
		 * page load, on `wp_enqueue_scripts`, and prints the config global outside the
		 * checkout fragment `update_checkout` re-renders. `window.woodev_pickup_config_*`
		 * therefore never changes for the life of the page: a nonce baked into it cannot
		 * become fresh again no matter how late the browser reads it. A checkout page left
		 * open past the nonce's life then answers the select route with
		 * `403 rest_cookie_invalid_nonce`. This node is the refresh channel — it lives in a
		 * fragment WooCommerce replaces on every `update_checkout`, so a page the customer
		 * is actively using keeps a nonce minted seconds ago.
		 *
		 * WHY THE FOOTER, not the checkout form. WooCommerce applies fragments by
		 * document-wide selector match, so the node does not have to live inside the
		 * order-review markup for the replacement to work. Keeping it out of the form avoids
		 * competing with the §8 checkout-field layer, which re-places its own anchors inside
		 * the form on `updated_checkout`.
		 *
		 * WHAT THIS DOES NOT COVER. A login or a logout invalidates every nonce IMMEDIATELY
		 * — the session token changes — and no amount of refreshing helps a nonce minted for
		 * a session that no longer exists. A page nobody touches never fires
		 * `update_checkout` at all, so its node is never replaced. Both cases still end in a
		 * 403, and belong to the browser-side «страница устарела» message (the `stalePage`
		 * string) rather than here. This narrows the window; it does not close it.
		 *
		 * Gated on `is_checkout()` for the same reason {@see self::enqueue_assets()} is: the
		 * picker only ever mounts there, and a stray hidden node (plus a needlessly minted
		 * nonce) in every page's footer is not something a vendored framework should print.
		 * The FRAGMENT below is deliberately NOT gated — `update_order_review` is a WC-ajax
		 * request where `is_checkout()` is false, so the same guard there would silently
		 * disable the whole channel.
		 *
		 * @internal
		 *
		 * @since 2.0.2
		 *
		 * @return void
		 */
		public function print_nonce_node(): void {
			if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
				return;
			}

			$markup = $this->nonce_node_markup();

			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped at build time.
			echo $markup;
		}

		/**
		 * Replaces the nonce node on every checkout refresh (issue #157).
		 *
		 * Keyed by `'#' . nonce_node_id()` — the selector WooCommerce matches against the
		 * live document — and carries a nonce minted during THIS request, which is the
		 * entire point: see {@see self::print_nonce_node()} for why the localized config's
		 * own `nonce` can never be refreshed, and for what this still does not cover.
		 *
		 * Adds exactly one key and returns the array it was given; the fragment array is
		 * shared with WooCommerce's own order-review fragment and with every other plugin's.
		 *
		 * @internal
		 *
		 * @since 2.0.2
		 *
		 * @param array<string, string> $fragments the checkout fragments collected so far.
		 *
		 * @return array<string, string>
		 */
		public function inject_nonce_fragment( array $fragments ): array {
			$fragments[ '#' . $this->nonce_node_id() ] = $this->nonce_node_markup();

			return $fragments;
		}

		/**
		 * Builds the nonce node's markup.
		 *
		 * Shared by {@see self::print_nonce_node()} and {@see self::inject_nonce_fragment()}
		 * so the initially printed node and its replacement cannot diverge in id, attribute
		 * name, or shape — a fragment whose markup no longer matches the node it replaces is
		 * a silently dead channel, not a visible error.
		 *
		 * @since 2.0.2
		 *
		 * @return string escaped, ready to echo.
		 */
		private function nonce_node_markup(): string {
			return sprintf(
				'<span id="%1$s" data-woodev-pickup-nonce="%2$s" hidden></span>',
				esc_attr( $this->nonce_node_id() ),
				esc_attr( wp_create_nonce( 'wp_rest' ) )
			);
		}

		/**
		 * Registers the `woodev/v1` pickup-points REST routes for this handler.
		 *
		 * Constructs {@see Pickup_Controller} with the SAME {@see Point_Source} this
		 * handler re-checks against, and with this handler's own request-context readers —
		 * {@see self::current_cart_weight_grams()} and {@see self::rest_payment_method()}
		 * — as its cart-weight and payment-method callables, closing the asymmetry where
		 * §8's `Checkout_Handler::register()` wires its own REST controller but nothing
		 * wired this one.
		 *
		 * The points/detail GET requests these routes actually serve fire on map panning,
		 * before the checkout form is ever posted, so `$_POST['payment_method']` is empty.
		 * That is NOT the same as the payment method being unknown — the "unknown is
		 * permissive" rule {@see Constraint_Checker::check()} documents was written for a
		 * carrier's genuinely sparse list response, where the framework has no way to learn
		 * the missing value at all. Here the value is knowable: WooCommerce writes the
		 * customer's live choice to `WC()->session` on every `update_order_review` ajax call
		 * the checkout form fires the instant a payment method is picked, and
		 * {@see self::rest_payment_method()} reads it — see that method's own docblock for
		 * why treating this as permissive was the bug an SP-5 rig e2e caught, not a
		 * legitimate use of the sparse-response rule. That fallback is REST-only by design:
		 * {@see self::handle_checkout_process()} deliberately uses the separate, POST-only
		 * {@see self::checkout_payment_method()} instead — see that method's docblock for
		 * why the checkout path must never inherit this one's session fallback.
		 *
		 * @internal
		 *
		 * @since 2.0.2
		 *
		 * @return void
		 */
		public function register_rest(): void {
			$controller = new Pickup_Controller(
				$this->plugin_id,
				$this->source,
				[ $this, 'current_cart_weight_grams' ],
				[ $this, 'rest_payment_method' ],
				[ $this, 'rest_shipping_method' ],
				// Task 15 (issue #159): `null` when `$this->plugin` was never wired, which
				// keeps every Point_Query location-context-free — Pickup_Controller's own
				// default — exactly as before this parameter existed.
				null !== $this->plugin ? [ $this, 'location_context' ] : null,
				// #959: the admin routes' explicit-record twin of the callable above.
				null !== $this->plugin ? [ $this, 'location_context_for' ] : null
			);

			$controller->register_routes();

			// #959: the admin order wizard's list + detail routes (capability-gated).
			$controller->register_admin_routes();
		}

		/**
		 * Enqueues the picker's frontend assets on the checkout page.
		 *
		 * Registers handles for JS/CSS files owned by SP-5 tasks — the dataSource
		 * (`pickup-datasource.js`, Task 11), the geometry/colour helpers
		 * (`pickup-geo.js`, Task 9, no dependencies of its own — pure functions), the
		 * framework-owned panels (`pickup-panels.js`, Tasks 12-16, depends on `pickup-geo.js`
		 * for its distance/colour arithmetic), the mount script (`pickup-mount.js`, Task 12),
		 * the active provider's script (`map-provider-{$provider}.js`, Tasks 13/14 — depends on
		 * `pickup-geo.js` too: `map-provider-yandex.js` calls its `safeColor()`/`nearest()`/
		 * `boundsFor()`/`matchPoints()`) and the pickup panels' own stylesheet (`pickup.css`,
		 * Task 15). Any of these is still skipped entirely via
		 * {@see self::enqueue_style_if_built()}/{@see self::enqueue_script_if_built()}'s
		 * {@see self::asset_exists()} check rather than enqueueing a `href`/`src` that would
		 * 404 — a missing tag is invisible, but a 404ing one next to fully wired assets is a
		 * live checkout regression. (The modal shell — `woodev-modal.js` AND its chrome
		 * stylesheet `woodev-modal.css` — is a framework-level asset pair since the pickup-map
		 * presentation rework's Tasks 1/3 moved both out of this module entirely; each is
		 * registered ONCE, framework-side, by {@see \Woodev_Plugin::frontend_enqueue_scripts()}
		 * under the shared `woodev-modal` handle (scripts and styles are separate WP registries,
		 * so the shared name is not a collision). This method only ever lists `woodev-modal` as
		 * a script/style dependency, same as any other subsystem that needs a dialog would,
		 * never re-registers it.) The mount config is therefore localized only when the mount
		 * script itself was actually enqueued (it now always is, since every one of its
		 * declared dependencies — including `pickup-geo.js`, `pickup-panels.js` and the provider
		 * handle — is a registered handle as of this fix; see
		 * {@see PickupHandlerTest::test_enqueue_assets_enqueues_only_the_assets_already_built()}).
		 *
		 * LOAD ORDER (Task 20): a UMD-ish file that reads `window.WoodevPickupGeo`/
		 * `window.WoodevPickupPanels` at CALL time (not require time — see those files' own
		 * docblocks) still needs the script actually present in the DOM before the mount runs
		 * — WP's own dependency resolution is what guarantees that, which is why `pickup-mount`
		 * declares `woodev-pickup-geo`/`woodev-pickup-panels`/the provider handle as real
		 * dependencies here rather than relying on enqueue ORDER (WP does not guarantee
		 * source order matches enqueue-call order; only the `deps` array does).
		 *
		 * TWO SURFACES, ONE SESSION (SP-11 C-2b, #1089): the picker session itself is
		 * `pickup-session.js`, shared by both checkouts. The classic checkout gets the mount on
		 * top of it, with the config localized onto the mount as before. A page whose content holds
		 * the Checkout block ({@see \Woodev\Framework\Shipping\Checkout\Blocks\Checkout_Surface})
		 * gets the config under the same global name localized onto the session script instead,
		 * because its button is a React inner block. Where that page is also `is_checkout()` the
		 * mount rides on top too (#1538): a theme can draw the classic form over such a page, and
		 * the two cases cannot be told apart before the body is rendered. The mount is inert on a
		 * real block checkout — it only fills `[data-woodev-pickup-slot]` anchors.
		 *
		 * @internal
		 *
		 * @since 2.0.2
		 * @since 2.1.9 Adds the mount next to the block config on an `is_checkout()` page whose
		 *              content holds the Checkout block (#1538).
		 *
		 * @return void
		 */
		public function enqueue_assets(): void {
			// WooCommerce's `is_checkout()` answers for the store's configured checkout page and for a
			// classic form — NOT for another page that carries the Checkout block (WC 11.1:
			// `CartCheckoutUtils::is_page_type()` looks for the shortcode and the classic-shortcode
			// block only). The block renders its pickup button there all the same, and without the
			// session and the config the button has nothing to open (#1089).
			$block_only  = \Woodev\Framework\Shipping\Checkout\Blocks\Checkout_Surface::is_block_only();
			$is_checkout = function_exists( 'is_checkout' ) && is_checkout();

			if ( ! $block_only && ! $is_checkout ) {
				return;
			}

			$provider_handle = $this->map_provider->get_script_handle();

			$this->enqueue_script_if_built( 'woodev-pickup-datasource', 'js/frontend/pickup-datasource.js', [] );
			$this->enqueue_script_if_built( 'woodev-pickup-geo', 'js/frontend/pickup-geo.js', [] );
			$this->enqueue_script_if_built(
				'woodev-pickup-panels',
				'js/frontend/pickup-panels.js',
				[ 'woodev-pickup-geo' ]
			);
			$this->enqueue_script_if_built(
				$provider_handle,
				'js/frontend/map-provider-' . $this->map_provider->get_id() . '.js',
				[ 'woodev-pickup-geo' ]
			);

			// SP-11 C-2b (#1089): the picker session itself — the modal shell, the provider, the panels
			// and the fetch orchestration — is surface-neutral and shared by both checkouts.
			$session_enqueued = $this->enqueue_script_if_built(
				'woodev-pickup-session',
				'js/frontend/pickup-session.js',
				[
					'woodev-modal',
					'woodev-pickup-datasource',
					'woodev-pickup-geo',
					'woodev-pickup-panels',
					$provider_handle,
				]
			);

			// A page whose content holds the Checkout block gets the config on the session script: its
			// button is a React inner block (Checkout\Blocks\Pickup_Blocks) that opens the same session
			// and reads the same config.
			$config_on_session = $block_only && $session_enqueued;

			if ( $config_on_session ) {
				wp_localize_script(
					'woodev-pickup-session',
					'woodev_pickup_config_' . $this->config_object_suffix(),
					$this->get_js_config()
				);
			}

			// #1538: the mount is added ALONGSIDE the block config, never instead of it. A theme can
			// draw the classic checkout form over a page whose content holds the Checkout block
			// (`is_checkout()` is true there and the content is never rendered), and
			// `wp_enqueue_scripts` runs before the body, so the two cases cannot be told apart here.
			// On a real block checkout the mount is inert: it fills `[data-woodev-pickup-slot]`
			// anchors, which only the classic field layer creates. A page that is not `is_checkout()`
			// (another page carrying the block, #1089) has no classic form to mount into.
			// `woodev-modal`: the framework-registered chrome stylesheet (D-13) — declared as a
			// dependency, never re-registered.
			$this->enqueue_style_if_built( 'woodev-pickup-styles', 'css/frontend/pickup.css', [ 'woodev-modal' ] );

			if ( ! $is_checkout ) {
				return;
			}

			// `jquery`: the mount script binds `updated_checkout` through jQuery when it is
			// present (see pickup-mount.js's own docblock) — declared explicitly here rather
			// than free-riding on `checkout-field-classic.js` happening to also require it.
			$mount_enqueued = $this->enqueue_script_if_built(
				'woodev-pickup-mount',
				'js/frontend/pickup-mount.js',
				[
					'jquery',
					'woodev-modal',
					'woodev-pickup-datasource',
					'woodev-pickup-geo',
					'woodev-pickup-panels',
					$provider_handle,
					'woodev-pickup-session',
				]
			);

			// With the config already on the session script (a block-content page) the mount, which
			// depends on that script, reads the same global; localizing it twice would print it twice.
			if ( $mount_enqueued && ! $config_on_session ) {
				wp_localize_script(
					'woodev-pickup-mount',
					'woodev_pickup_config_' . $this->config_object_suffix(),
					$this->get_js_config()
				);
			}
		}

		/**
		 * Registers the picker's browser assets for the admin order wizard's delivery step
		 * (#710 spec D3, card #970) and returns the script handles the wizard bundle must depend on.
		 *
		 * The storefront path ({@see self::enqueue_assets()}) is gated on `is_checkout()` and
		 * hangs everything off the mount script; the wizard mounts NO `pickup-mount.js` (it is
		 * checkout-bound) — it needs only the parts that draw and fetch: the data source, the
		 * geometry helpers, the panels and the active map provider. They are REGISTERED here and
		 * loaded by the wizard bundle's own dependency list, so nothing is printed on an orders
		 * page a manager never opens the wizard on beyond what the bundle already pulls.
		 *
		 * The stylesheet is enqueued WITHOUT the `woodev-modal` dependency the checkout path
		 * declares: that handle is registered on the storefront only, and a style depending on an
		 * unregistered handle is dropped silently by WordPress. The picker's own rules do not need
		 * it — the wizard shows the picker inside its own dialog, not in a second one (O10).
		 *
		 * A script whose file is not built is skipped, exactly like the storefront path.
		 *
		 * @since 2.0.2
		 *
		 * @return string[] the registered script handles, in dependency order.
		 */
		public function register_admin_wizard_assets(): array {

			$provider_handle = $this->map_provider->get_script_handle();

			$scripts = [
				'woodev-pickup-datasource' => [ 'js/frontend/pickup-datasource.js', [] ],
				'woodev-pickup-geo'        => [ 'js/frontend/pickup-geo.js', [] ],
				'woodev-pickup-panels'     => [ 'js/frontend/pickup-panels.js', [ 'woodev-pickup-geo' ] ],
				$provider_handle           => [ 'js/frontend/map-provider-' . $this->map_provider->get_id() . '.js', [ 'woodev-pickup-geo' ] ],
			];

			$handles = [];

			foreach ( $scripts as $handle => list( $relative, $deps ) ) {

				$path = self::asset_path( $relative );

				if ( ! static::asset_exists( $path ) ) {
					continue;
				}

				wp_register_script( $handle, self::asset_url( $relative ), $deps, self::asset_version( $path ), true );

				$handles[] = $handle;
			}

			$this->enqueue_style_if_built( 'woodev-pickup-styles', 'css/frontend/pickup.css' );

			return $handles;
		}

		/**
		 * The picker's JS config for the admin order wizard (#710 spec D3, card #970): the
		 * storefront's own config ({@see self::get_js_config()}) built WITHOUT the visitor's
		 * state and pointed at the admin surface.
		 *
		 * - `restRoot` is the ADMIN points route (`shipping/orders/pickup/{plugin}/points`, #959),
		 *   which takes the destination, weight and payment method explicitly.
		 * - the remembered selection, the chosen address and the customer's location block are the
		 *   visitor's session state — the admin is not the buyer, so they are never read
		 *   ({@see self::build_js_config()}).
		 * - address replacement follows the store's `pickup_replace_address` setting, like the
		 *   checkout. The wizard has one delivery address, so its browser always writes there;
		 *   `billingOnly` is false because there is no checkout-style live target to resolve.
		 *   Close-on-select remains off: the picker lives inside the wizard step.
		 * - the REST nonce is dropped; the orders page carries its own (`window.woodevShippingOrders`).
		 *
		 * @since 2.0.2
		 *
		 * @return array<string, mixed> see {@see self::get_js_config()} for the shape.
		 */
		public function get_admin_wizard_js_config(): array {

			$config = $this->build_js_config( false );

			$config['restRoot']       = rtrim( rest_url( 'woodev/v1' ), '/' ) . '/shipping/orders/pickup/' . $this->plugin_segment() . '/points';
			$config['nonce']          = '';
			$config['nonceNodeId']    = '';
			$config['replaceAddress'] = [
				'enabled'     => (bool) Pickup_Map_Settings::current()->get_value( 'pickup_replace_address' ),
				'billingOnly' => false,
			];
			$config['selection']      = [
				'close'           => false,
				'refreshCheckout' => false,
			];

			return $config;
		}

		/**
		 * Enqueues one script handle, but only when its file actually exists on disk.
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
		 * @since 2.0.2
		 *
		 * @param string   $handle   the style handle to register.
		 * @param string   $relative path relative to the assets directory.
		 * @param string[] $deps     style dependencies — e.g. the framework-registered
		 *                           `woodev-modal` chrome stylesheet (D-13). Never re-registers
		 *                           a dependency handle, only declares it; see class docblock.
		 *
		 * @return bool true when the style was enqueued; false when its file is missing.
		 */
		private function enqueue_style_if_built( string $handle, string $relative, array $deps = [] ): bool {
			$path = self::asset_path( $relative );

			if ( ! static::asset_exists( $path ) ) {
				return false;
			}

			wp_enqueue_style( $handle, self::asset_url( $relative ), $deps, self::asset_version( $path ) );

			return true;
		}

		/**
		 * Reads the posted value of the managed pickup field.
		 *
		 * Guards with `is_scalar()` before casting: an array-valued `$_POST[$field_id]`
		 * (e.g. a malformed or multi-value form field) would otherwise emit an "Array to
		 * string conversion" notice, silently become the literal string `"Array"`, and
		 * trigger a pointless carrier lookup for point id `"Array"`.
		 *
		 * @since 2.0.2
		 *
		 * @return string sanitized field value, or empty string when absent or non-scalar.
		 */
		protected function posted_field_value(): string {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WC verifies the nonce before hooks fire.
			$value = $_POST[ $this->field_id ] ?? '';

			return is_scalar( $value ) ? wc_clean( (string) wp_unslash( $value ) ) : '';
		}

		/**
		 * Returns the payment method id the customer is checking out with — the fourth
		 * callable {@see Pickup_Controller} is constructed with, feeding
		 * {@see Constraint_Checker}'s COD gate on the points/detail/select REST routes.
		 *
		 * `$_POST['payment_method']` wins when present — the checkout form's own posted
		 * value, current for a checkout-page request. It falls back to WooCommerce's own
		 * record of the live choice, `WC()->session->get( 'chosen_payment_method' )`, for
		 * the points/detail/select routes: those are GET/standalone-POST requests the
		 * checkout form's fields are never part of (mirrors
		 * {@see self::rest_shipping_method()}'s own reasoning).
		 *
		 * Bridges the WC context itself (issue #174) before the session fallback: a plain
		 * REST route never gets `WC()->session` for free — see
		 * {@see self::bridge_wc_context()}'s own docblock. This method used to resolve the
		 * session fallback correctly ONLY because {@see Pickup_Controller} happens to call
		 * `cart_weight` (which bridges via {@see self::current_cart_weight_grams()}) before
		 * `payment_method` at every one of its call sites — the same implicit ordering
		 * {@see self::rest_shipping_method()} depended on. `bridge_wc_context()` is
		 * idempotent, so bridging here too costs nothing on the real path, and it is placed
		 * AFTER the `$_POST` check so a posted value never pays for a needless
		 * `wc_load_cart()`.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Bridges the WC context itself before the session fallback, instead of
		 *              depending on a caller having already done so (issue #174).
		 * @since 2.0.2 A gateway the request itself declares, when it is one the store offers
		 *              right now, is read before the session ({@see self::declared_payment_method()},
		 *              SP-11 C-2b #1089).
		 *
		 * @return string sanitized payment method id, or empty string when neither source
		 *                has one.
		 */
		public function rest_payment_method(): string {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WC verifies the nonce before hooks fire.
			$posted = $_POST['payment_method'] ?? '';
			$posted = is_scalar( $posted ) ? wc_clean( (string) wp_unslash( $posted ) ) : '';

			if ( '' !== $posted ) {
				return $posted;
			}

			$this->bridge_wc_context();

			$declared = $this->declared_payment_method();

			if ( '' !== $declared ) {
				return $declared;
			}

			$chosen = $this->wc_session_chosen_payment_method();

			return is_scalar( $chosen ) ? wc_clean( (string) $chosen ) : '';
		}

		/**
		 * The gateway a points/detail request DECLARES in its own query string
		 * (`?payment_method=`), or `''` — the block checkout's live choice (SP-11 C-2b, #1089).
		 *
		 * The block checkout keeps the chosen gateway in the browser: WooCommerce writes
		 * `chosen_payment_method` into the session only when the order is placed, so the
		 * session {@see self::rest_payment_method()} falls back to can still hold the gateway
		 * of an EARLIER checkout. A stale cash-on-delivery there marks every point that takes
		 * no cash as not selectable, and the picker then offers no way to confirm it — although
		 * the confirmation itself ({@see Store_Api_Pickup::update()}) is sent with the live
		 * gateway and would pass.
		 *
		 * VERIFIED, never trusted: the value counts only when it names a gateway the store
		 * offers right now ({@see self::payment_gateway_available()}) — the same check the
		 * confirmation makes on the same client-declared value. Anything else is ignored and
		 * the session answers, as before. The verdict this feeds is advisory either way: the
		 * confirmation and the pre-payment validation re-check the point against the gateway
		 * of the request and of the order.
		 *
		 * The classic checkout never sends the parameter (`pickup-mount.js`:
		 * `getRequestContext()` answers `null`), so its requests are read exactly as before.
		 *
		 * @since 2.0.2
		 *
		 * @return string
		 */
		protected function declared_payment_method(): string {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a public read route; the value is only matched against the live gateway registry.
			$declared = $_GET['payment_method'] ?? '';
			$declared = is_scalar( $declared ) ? substr( wc_clean( (string) wp_unslash( $declared ) ), 0, 128 ) : '';

			return '' !== $declared && $this->payment_gateway_available( $declared ) ? $declared : '';
		}

		/**
		 * Whether `$gateway_id` is a payment gateway the store offers for the current cart.
		 *
		 * `protected` as a test seam, for the reason {@see self::wc_session_chosen_payment_method()}
		 * documents: `WC()` itself is never mocked.
		 *
		 * @since 2.0.2
		 *
		 * @param string $gateway_id Gateway id.
		 *
		 * @return bool
		 */
		protected function payment_gateway_available( string $gateway_id ): bool {
			return function_exists( 'WC' ) && isset( WC()->payment_gateways()->get_available_payment_gateways()[ $gateway_id ] );
		}

		/**
		 * Returns the shipping method id the customer is checking out with — the fifth
		 * callable {@see Pickup_Controller} is constructed with, consumed only by its
		 * `.../select` route's domain seam.
		 *
		 * `public`, not `protected`, for the same reason
		 * {@see self::current_cart_weight_grams()} is: it is handed over as a callable array
		 * and invoked from OUTSIDE this class's scope.
		 *
		 * Reads WooCommerce's own record of the live choice —
		 * `WC()->session->get( 'chosen_shipping_methods' )`, a per-package array WooCommerce
		 * rewrites on every `update_order_review` ajax call — rather than `$_POST`, which
		 * {@see self::rest_payment_method()} can still try first: the selection request is a
		 * standalone POST fired from the modal, so the checkout form's own
		 * `shipping_method[0]` is simply not part of it. Package 0 is the primary method,
		 * matching {@see \Woodev\Framework\Shipping\Checkout\Checkout_Handler}'s reading of
		 * the posted value.
		 *
		 * The `:instance_id` suffix is stripped for the reason that class's own
		 * `normalize_method_id()` documents: condition specs, the `requires_pickup` list and
		 * the JS store all speak the BARE method id, so a domain seam handed
		 * `carrier_pickup:3` would fail every comparison the rest of the framework makes
		 * against `carrier_pickup`.
		 *
		 * Bridges the WC context itself (issue #174): a plain REST route (this method's own
		 * caller, {@see Pickup_Controller}) never gets `WC()->session` for free the way a
		 * front-end request does — see {@see self::bridge_wc_context()}'s own docblock. This
		 * method used to resolve correctly ONLY because {@see Pickup_Controller} happens to
		 * call `cart_weight` (which bridges via {@see self::current_cart_weight_grams()})
		 * before `shipping_method` at every one of its call sites — an implicit ordering
		 * nothing enforced or tested. `bridge_wc_context()` is idempotent (a no-op once the
		 * cart is already present), so calling it here too costs nothing on the real path.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Bridges the WC context itself instead of depending on a caller
		 *              having already done so (issue #174).
		 *
		 * @return string bare method id, or empty string when WooCommerce cannot tell us.
		 */
		public function rest_shipping_method(): string {
			$this->bridge_wc_context();

			$chosen = $this->wc_session_chosen_shipping_methods();

			if ( ! is_array( $chosen ) || ! isset( $chosen[0] ) || ! is_scalar( $chosen[0] ) ) {
				return '';
			}

			return explode( ':', (string) wc_clean( (string) $chosen[0] ) )[0];
		}

		/**
		 * Reads WooCommerce's own record of the customer's live shipping-method choice —
		 * `WC()->session->get( 'chosen_shipping_methods' )` — or `null` when WooCommerce is
		 * unavailable or no session has been started yet.
		 *
		 * `protected` for the same test-seam reason as
		 * {@see self::wc_session_chosen_payment_method()}: a probe overrides this single line
		 * rather than `WC()` having to be a real function in the unit-test process.
		 *
		 * @since 2.0.2
		 *
		 * @return mixed the raw session value, or null when unavailable.
		 */
		protected function wc_session_chosen_shipping_methods() {
			if ( ! function_exists( 'WC' ) || ! WC()->session ) {
				return null;
			}

			return WC()->session->get( 'chosen_shipping_methods' );
		}

		protected function checkout_payment_method(): string {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WC verifies the nonce before hooks fire.
			$posted = $_POST['payment_method'] ?? '';

			return is_scalar( $posted ) ? wc_clean( (string) wp_unslash( $posted ) ) : '';
		}

		/**
		 * Reads WooCommerce's own record of the customer's live payment-method choice —
		 * `WC()->session->get( 'chosen_payment_method' )` — or `null` when WooCommerce is
		 * unavailable or no session has been started yet (WC loaded but no session store
		 * started, the same "not wrong, just not there yet" case
		 * {@see self::wc_cart()} guards for the cart).
		 *
		 * `protected`, not inlined into {@see self::rest_payment_method()}: a test
		 * subclass overrides this single line to exercise the fallback's precedence and
		 * value handling WITHOUT `WC()` needing to be a real function in the unit-test
		 * process — see {@see self::asset_exists()}'s own docblock for why this project's
		 * test doubles override a single forwarding seam rather than faking WordPress
		 * globals. Every real call site is this method's own default body; only
		 * `PickupHandlerTest`'s probes override it. NOT used by
		 * {@see self::checkout_payment_method()} — that reader is deliberately POST-only.
		 *
		 * @since 2.0.2
		 *
		 * @return mixed the raw session value, or null when unavailable.
		 */
		protected function wc_session_chosen_payment_method() {
			if ( ! function_exists( 'WC' ) || ! WC()->session ) {
				return null;
			}

			return WC()->session->get( 'chosen_payment_method' );
		}

		/**
		 * Returns the current WooCommerce cart weight in GRAMS.
		 *
		 * `public`, not `protected`: {@see self::register_rest()} hands this method,
		 * `[ $this, 'current_cart_weight_grams' ]`, to {@see Pickup_Controller} as its
		 * injected cart-weight callable — a PHP callable array invoked from OUTSIDE this
		 * class's scope requires public visibility, or the call fatals with "Call to
		 * protected method ... from scope Pickup_Controller".
		 *
		 * On `woocommerce_after_checkout_validation` ({@see self::handle_checkout_process()}) the
		 * cart is already loaded — WooCommerce guarantees a live cart/session by the time
		 * that hook fires — so the load-fallback below never triggers there; a `0` from
		 * THAT caller still only means an actually-empty cart (or `WC()` being unavailable,
		 * e.g. in a unit test), exactly as before this fix. This method's behaviour on that
		 * call site is unchanged.
		 *
		 * The points/detail REST routes ({@see self::register_rest()}) are a different
		 * story: WooCommerce does NOT initialize `WC()->cart` for a plain custom REST route
		 * (only the core Store API does, via `wc_load_cart()`, for this exact reason) — a
		 * customer panning the map before `update_order_review` has ever run finds
		 * `WC()->cart` null even though a real cart/session exists. Returning `0`
		 * unconditionally in that case (the previous behaviour) silently disabled the §4.5
		 * weight-limit gate for every map request. `wc_load_cart()` (WC 3.6+, guarded by
		 * {@see self::wc_load_cart_available()}) is exactly what the Store API itself calls
		 * to bridge this gap, so this method now does the same — but ONLY when the cart is
		 * not already loaded, never a redundant reload on the checkout-process path.
		 * {@see Pickup_Controller::get_points_data()} and
		 * {@see Pickup_Controller::get_point_data()} each invoke this callable at most ONCE
		 * per REST request — never once per returned point — so the extra initialization
		 * cost lands once per debounced map pan (client-side, 300ms), not once per point on
		 * screen; the same amortization the Store API's own callers already accept for the
		 * identical `wc_load_cart()` call. A cart that still cannot be loaded (WooCommerce
		 * absent, or the load itself leaves `WC()->cart` null) legitimately stays `0` —
		 * permissive, matching {@see Pickup_Controller}'s own docblock for why `0` is a
		 * frequent, expected answer on this path.
		 *
		 * Delegates the actual unit conversion to
		 * {@see Constraint_Checker::to_grams()}, the single conversion authority both this
		 * class and {@see Pickup_Controller} must share.
		 *
		 * @since 2.0.2
		 *
		 * @return int
		 */
		public function current_cart_weight_grams(): int {
			$this->bridge_wc_context();

			$cart = $this->wc_cart();

			if ( ! $cart ) {
				return 0;
			}

			return Constraint_Checker::to_grams( $cart->get_cart_contents_weight() );
		}

		/**
		 * Raises WooCommerce's session and cart when this request has neither — the same
		 * `wc_load_cart()` bridge WooCommerce's own Store API makes
		 * ({@see \Automattic\WooCommerce\StoreApi\Utilities\CartController}), for the same
		 * reason: `WooCommerce::init()` loads them only for a FRONT-END request
		 * (`class-woocommerce.php:891`, gated on `is_request( 'frontend' )`, which excludes
		 * every REST request at `:604`), so a route serving the picker starts with neither.
		 *
		 * Extracted from {@see self::current_cart_weight_grams()} in issue #324 because a
		 * SECOND caller needs it and needs it EARLIER: {@see self::current_location_record()}
		 * reads a guest's record out of `WC()->session`, and
		 * {@see \Woodev\Framework\Shipping\Rest_Api\Pickup_Controller::get_points_data()}
		 * asks for the location context two lines BEFORE it asks for the cart weight. The
		 * weight call was raising the session for the record path by accident, and too late
		 * to help it.
		 *
		 * Guarding on the CART rather than the session is deliberate and safe: `wc_load_cart()`
		 * raises both together, so a cart present means the bridge has already run, and a cart
		 * absent in a REST request means no session either. Idempotent, and a no-op on a
		 * front-end request where WooCommerce already did this at `init`.
		 *
		 * @since 2.0.2
		 *
		 * @return void
		 */
		protected function bridge_wc_context(): void {
			if ( $this->wc_cart() || ! $this->wc_load_cart_available() ) {
				return;
			}

			$this->load_wc_cart();
		}

		/**
		 * Reads the live `WC()->cart`, or `null` when WooCommerce is unavailable or no
		 * cart has been initialized for this request yet.
		 *
		 * `protected`, not inlined into {@see self::current_cart_weight_grams()}: a test
		 * subclass overrides this single line to simulate every cart-availability
		 * combination WITHOUT `WC()` needing to be a real function in the unit-test
		 * process — mirrors {@see self::asset_exists()}'s own seam, added for the identical
		 * reason (there, faking a built asset without writing one to disk; here, faking a
		 * WooCommerce global without loading WooCommerce). Every real call site is this
		 * method's own default body; only `PickupHandlerTest`'s probes override it.
		 *
		 * @since 2.0.2
		 *
		 * @return object|null
		 */
		protected function wc_cart() {
			return function_exists( 'WC' ) ? WC()->cart : null;
		}

		/**
		 * Reports whether `wc_load_cart()` exists (WooCommerce 3.6+).
		 *
		 * `protected` for the same test-seam reason as {@see self::wc_cart()}.
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		protected function wc_load_cart_available(): bool {
			return function_exists( 'wc_load_cart' );
		}

		/**
		 * Initializes the WooCommerce cart via `wc_load_cart()` — the same call WooCommerce's
		 * own Store API makes to bridge the identical gap (see
		 * {@see self::current_cart_weight_grams()}'s own docblock).
		 *
		 * `protected` for the same test-seam reason as {@see self::wc_cart()}: a probe
		 * overrides this to simulate a successful (or still-failed) load without the real
		 * `wc_load_cart()` function needing to exist in the unit-test process.
		 *
		 * @since 2.0.2
		 *
		 * @return void
		 */
		protected function load_wc_cart(): void {
			wc_load_cart();
		}

		/**
		 * Gets the record the pickup MAP addresses itself by (Task 15; issue #159), or
		 * `null` when {@see self::$plugin} was not wired, or the layer has no record at
		 * all yet.
		 *
		 * PREFERS the settlement-level record
		 * ({@see \Woodev\Framework\Shipping\Location\Location_Service::get_customer_record_at()})
		 * and FALLS BACK to the current record — deliberately the OPPOSITE asymmetry from
		 * `Provider_Selection_Scope::current_locality()` (#334), which refuses (`''`)
		 * rather than fall back. The two callers have opposite failure modes: a fallback
		 * STORAGE KEY silently mis-files the customer's chosen pickup point, so #334
		 * refuses instead. A REFUSED map, on the other hand, is a REGRESSION — a customer
		 * who typed an address without ever picking a settlement (the cascade's backwards
		 * fill writes the settlement FIELD's text but creates no settlement RECORD) would
		 * see «в этом населённом пункте нет пунктов выдачи» on a map that works today.
		 * See `docs-internal/specs/2026-08-15-location-chain-design.md` → "Deliberately
		 * OUT of scope" for the full reasoning (issue #336).
		 *
		 * `protected` — same test-seam reasoning as every other accessor on this class
		 * (see {@see self::selection()}): a probe substitutes a
		 * {@see \Woodev\Framework\Shipping\Location\Location_Service} without `WC()`
		 * needing to be a real function in the unit-test process.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Prefers the settlement-level record over the current one, falling
		 *              back to the current record only when the chain holds no settlement
		 *              (issue #336) — previously this always returned the current record,
		 *              which after an address pick is the DEEPEST settlement component of
		 *              the address row, not the one the customer chose (issue #336's rig
		 *              measurement: 9 of 10 addresses under «г Пушкино» nested a different
		 *              settlement).
		 *
		 * @return Location_Record|null
		 */
		protected function current_location_record(): ?Location_Record {
			if ( null === $this->plugin ) {
				return null;
			}

			/*
			 * Issue #324. A GUEST's record lives only in `WC()->session`, and the points
			 * route runs as a plain REST request, where WooCommerce starts no session — so
			 * without this the read finds nothing, the record is never attached to the
			 * Point_Query, and the source falls back to matching the raw locality key the
			 * browser sends, which matches nothing. Every guest saw «в выбранном населённом
			 * пункте нет пунктов выдачи» over a live, non-empty carrier response.
			 *
			 * It belongs HERE, at the read that needs a session, rather than at whichever
			 * routes happen to reach it today — that is the mistake #324 itself was: the
			 * sibling bridge on Location_Controller was documented by its callers, and the
			 * one caller it lacked stayed invisible.
			 */
			$this->bridge_wc_context();

			$service = $this->plugin->get_location_service();

			$settlement = $service->get_customer_record_at( Location_Record::LEVEL_SETTLEMENT );

			if ( null !== $settlement ) {
				return $settlement;
			}

			$current = $service->get_customer_record();

			return null !== $current ? $current['record'] : null;
		}

		/**
		 * Builds this handler's `location` REST/browser context (Task 15; issue #159): the
		 * customer's current {@see Location_Record} plus {@see self::$plugin}'s own resolved
		 * carrier identity for it — the enrichment {@see self::register_rest()} hands
		 * {@see \Woodev\Framework\Shipping\Rest_Api\Pickup_Controller} so every built
		 * {@see Point_Query} carries both (see {@see Point_Query::with_location()}).
		 *
		 * Returns `null` — never throws, and this is a PUBLIC, guest-facing route — for every
		 * case there is nothing to attach: no plugin wired, no current record yet, or the
		 * plugin's own adapter (reached via
		 * {@see \Woodev\Framework\Shipping\Location\Location_Service::resolve_for()}) THREW,
		 * a transient failure the adapter contract reserves for retryable conditions (see
		 * that method's own docblock) — the points fetch simply proceeds without location
		 * context rather than 500ing a route customers hit while merely panning a map. A
		 * carrier that genuinely does not serve the current locality is a DIFFERENT, legitimate
		 * outcome (`resolve_for()` answers `null`, not a throw) and is passed through as-is —
		 * {@see Point_Query::get_resolved_identity()} then correctly reports "this carrier does
		 * not serve this locality" to the {@see Point_Source}.
		 *
		 * `public`, unlike most of this class' own test seams — {@see self::register_rest()}
		 * hands `[ $this, 'location_context' ]` to {@see Pickup_Controller} as a callable
		 * INVOKED from that OTHER object, and PHP's callable-array visibility check is scoped
		 * to where the call happens, not where the array was built; a `protected` method here
		 * would fatal the very first time the controller called it.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Passes {@see self::current_location_record()}'s record explicitly to
		 *              {@see \Woodev\Framework\Shipping\Location\Location_Service::resolve_for()}
		 *              (issue #336) — that record now prefers the settlement level, and the
		 *              adapter must resolve the carrier city for the SAME record this method
		 *              returns, not re-derive the plain current record on its own.
		 *
		 * @return array{record: Location_Record, resolved_identity: mixed}|null
		 */
		public function location_context(): ?array {
			if ( null === $this->plugin ) {
				return null;
			}

			$record = $this->current_location_record();

			if ( null === $record ) {
				return null;
			}

			return $this->location_context_for( $record );
		}

		/**
		 * Builds the `location` context for an EXPLICIT record — {@see self::location_context()}
		 * minus the part that reads the visitor's own session (#959).
		 *
		 * The admin pickup routes hand {@see \Woodev\Framework\Shipping\Rest_Api\Pickup_Controller}
		 * this as its `$location_resolver`: an admin request has no visitor chain, so the record
		 * comes from the request and only the carrier-identity resolution is shared. Same
		 * contract as {@see self::location_context()}: `null` — never a throw — when no plugin
		 * is wired or the adapter throws; a carrier that does not serve the locality is a
		 * legitimate `resolved_identity` of `null`, passed through.
		 *
		 * `public` for the same callable-scope reason as {@see self::location_context()}.
		 *
		 * @since 2.0.2
		 *
		 * @param Location_Record $record the destination record.
		 *
		 * @return array{record: Location_Record, resolved_identity: mixed}|null
		 */
		public function location_context_for( Location_Record $record ): ?array {
			if ( null === $this->plugin ) {
				return null;
			}

			try {
				$resolved_identity = $this->plugin->get_location_service()->resolve_for( $this->plugin, $record );
			} catch ( \Throwable $exception ) {
				return null;
			}

			return [
				'record'            => $record,
				'resolved_identity' => $resolved_identity,
			];
		}

		/**
		 * Reports, via `_doing_it_wrong()`, a `Pickup_Handler` built WITHOUT `$plugin`
		 * while the shop's Location Provider layer is otherwise active (issue #746).
		 *
		 * THE DEFECT THIS CLOSES: {@see self::$plugin} being `null` degrades
		 * {@see self::location_context()} to `null`, {@see self::location_config_block()}
		 * to omitting the browser's `location` block entirely, and
		 * `pickup-mount.js::resolveLocalityKey()` to a silent fallback onto a DOM-read
		 * locality NAME instead of the layer's namespaced KEY (`provider_id:native_id`,
		 * the #159 contract) — with NO difference in observable behaviour on an
		 * unambiguous settlement name. A plugin author who forgets the constructor's last
		 * argument previously learned about this only in production, on an ambiguous name.
		 *
		 * GATED ON THE LAYER BEING ACTIVE, not merely on `$plugin` being `null` — a shop
		 * with no Location Provider configured at all has nothing to degrade FROM: every
		 * `Pickup_Handler` on it already addresses by name, wired or not, so warning every
		 * such shop's plugins would be noise about a choice that changes nothing.
		 * {@see self::location_layer_active()} (Location_Service::is_active(), the same
		 * method the layer itself exposes for exactly this "is it actually usable right
		 * now" question — see that method's own docblock) is deliberately independent of
		 * `$plugin`: it asks whether the SHOP's layer is active, not whether the plugin
		 * that failed to wire it would have known — reusing `$plugin->get_location_service()`
		 * here is impossible in the one case this method exists to catch, `$plugin` being
		 * `null`.
		 *
		 * RUNS FROM THE CONSTRUCTOR, not `register()`. Both fixture plugins in this repo
		 * construct and `register()` a `Pickup_Handler` back to back, on the same request,
		 * so timing never separates the two in practice; the constructor is also where
		 * {@see self::$plugin} is first known and where this class already runs an
		 * unconditional side effect on every build ({@see Shipping_Settings_Tab::declare_map_needed()}
		 * above). `Location_Provider_Registry::declare_needed()` — the gate
		 * {@see self::location_layer_active()} reads — runs from a plugin's `add_hooks()`
		 * at `plugins_loaded`, always before any shipping method (and therefore any
		 * `Pickup_Handler`) constructs on `init`, so the fleet-wide "is anything active"
		 * answer is already settled by the time this check runs.
		 *
		 * KEYED PER PLUGIN IDENTITY ({@see self::$plugin_id}), never a bare process-wide
		 * bool — see {@see self::$location_context_wiring_reconciled}'s own docblock for
		 * why: every plugin builds its own `Pickup_Handler`, so a single flag would only
		 * ever catch the first one built in a request (issue #736's own lesson, applied
		 * here before a `Pickup_Handler` equivalent of that defect could ship at all).
		 *
		 * @since 2.0.2
		 *
		 * @return void
		 */
		private function reconcile_location_context_wiring(): void {
			if ( null !== $this->plugin || ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
				return;
			}

			if ( ! empty( self::$location_context_wiring_reconciled[ $this->plugin_id ] ) ) {
				return;
			}

			self::$location_context_wiring_reconciled[ $this->plugin_id ] = true;

			if ( ! $this->location_layer_active() ) {
				return;
			}

			_doing_it_wrong(
				'Woodev\\Framework\\Shipping\\Pickup\\Pickup_Handler',
				sprintf(
					'Pickup_Handler for plugin "%1$s" was constructed without its $plugin argument (issue #159/#746) while the shop\'s Location Provider layer is active: location_context() returns null, the browser config carries no `location` block, and the pickup picker silently falls back to a DOM-read locality NAME instead of the layer\'s namespaced locality KEY. This is ambiguous addressing that works today only because the current locality name happens to be unique — pass the owning plugin as the constructor\'s last argument.',
					$this->plugin_id
				),
				'2.0.2'
			);
		}

		/**
		 * Whether the shop's Location Provider layer is active right now — a fresh,
		 * plugin-independent {@see Location_Service::is_active()} (Task 6's own "gate
		 * open, provider active, provider configured" question), used ONLY by
		 * {@see self::reconcile_location_context_wiring()} for the one case where
		 * `$plugin->get_location_service()` is unavailable: `$plugin` is `null`.
		 *
		 * Building a fresh {@see Location_Service} rather than requiring a plugin mirrors
		 * the same "just need the layer, no specific plugin" idiom already used by
		 * {@see \Woodev\Framework\Shipping\Location\Location_Settings} and
		 * {@see \Woodev\Framework\Shipping\Rest_Api\Location_Controller} — every
		 * collaborator {@see Location_Service::__construct()} takes is optional and
		 * defaults to the shared production singleton
		 * ({@see \Woodev\Framework\Shipping\Location\Location_Provider_Registry::instance()}),
		 * so this never builds a second, disagreeing registry.
		 *
		 * `protected` — the same test-seam discipline as {@see self::wc_cart()} and
		 * siblings: a test substitutes a fixed answer without the
		 * registry/provider/settings machinery `LocationServiceTest` already exercises
		 * for real.
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		protected function location_layer_active(): bool {
			return ( new Location_Service() )->is_active();
		}

		/**
		 * Builds the `location` block for {@see self::get_js_config()} (Task 15; issue #159):
		 * the current locality KEY, refreshed client-side by listening for the location
		 * cascade's own persisted-selection event
		 * ({@see \Woodev\Framework\Shipping\Location\Location_Service}'s customer-record store
		 * being the same one the cascade's `/select` route writes to).
		 *
		 * `null` — the whole block is OMITTED from the JS config — when {@see self::$plugin}
		 * was not wired, OR when it was wired but the layer is not USABLE right now
		 * ({@see \Woodev\Framework\Shipping\Location\Location_Service::is_active()} false: no
		 * active provider, or one that is not configured). The browser's own
		 * `resolveLocalityKey()` then falls back to its pre-existing DOM read, exactly as
		 * before this task — the SAME gate {@see \Woodev\Framework\Shipping\Checkout\Checkout_Config::build()}
		 * already applies to its own sibling `location` block (review finding F1: this method
		 * used to gate on `$plugin` alone, which meant a wired-but-never-configured provider
		 * still emitted `key: ''` and permanently disabled the DOM fallback — `pickup-mount.js`'s
		 * `resolveLocalityKey()` then sent that empty key to the server as the addressing
		 * locality itself, breaking the picker for every fresh checkout under the framework's
		 * default `off` locality policy). When `$plugin` IS wired AND the layer
		 * IS active, the block is ALWAYS present, `key: ''` included — an empty key is the
		 * layer genuinely having no current record yet, a real answer the browser must not
		 * paper over with a DOM guess (gotcha `an-empty-domain-key-is-not-a-key`) — but see
		 * `pickup-mount.js`'s own `resolveLocalityKey()` docblock (review finding F1, second
		 * half): an empty key is now never used to ADDRESS the points query either, it too
		 * falls back to the DOM read, same as an absent block.
		 *
		 * `implicit` (issue #309; spec D11/§4.6) is the flag
		 * {@see \Woodev\Framework\Shipping\Location\Location_Service::get_customer_record()}'s
		 * own docblock names this exact use case for — "a caller needs the flag too, e.g. to
		 * decide whether to still show a 'please choose your locality' prompt" —
		 * {@see self::current_location_record()} discards it on the very next line after
		 * reading it (it only ever needed the bare record, for {@see self::location_context()}),
		 * so this method reads {@see Location_Service::get_customer_record()} directly instead
		 * of going through that helper, to keep the flag. `false` whenever there is no record
		 * at all — an implicit flag is only meaningful attached to an actual record, same
		 * convention {@see \Woodev\Framework\Shipping\Checkout\Checkout_Config::build_location_block()}
		 * already uses for its own sibling `implicit` key.
		 *
		 * `current.key` follows the SAME settlement-preferred, current-record-fallback rule as
		 * {@see self::current_location_record()} (issue #336) — it is what
		 * `location-cascade.js` restores `entry.records['settlement']` from at boot, and what
		 * `pickup-mount.js` falls back to when a `woodev_location_applied` event carries no
		 * `settlementKey`. `implicit` stays tied to the CURRENT record, not the settlement one:
		 * it answers "was the customer's own current pick a real choice", a question about the
		 * current record regardless of which record addresses the map.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Also gates on {@see \Woodev\Framework\Shipping\Location\Location_Service::is_active()},
		 *              not just on {@see self::$plugin} being non-null (review finding F1,
		 *              rig-verified: a registered-but-unconfigured provider left the pickup
		 *              picker permanently disabled in every populated city).
		 * @since 2.0.2 Added `implicit` (issue #309; spec D11/§4.6) — a client-side consumer
		 *              seam for the flag {@see Location_Service::get_customer_record()} already
		 *              returns. It replaces an earlier attempt that marked the chain field with
		 *              a DOM attribute from `location-cascade.js`, which could not survive a
		 *              checkout re-render, a select2-rendering presentation mode, or two entries
		 *              sharing one location block.
		 * @since 2.0.2 Publishes `settlementKey` — the map's own addressing locality, the
		 *              settlement-level record's key or `''` (issue #336). `current`/`implicit`
		 *              keep their exact prior meaning: an earlier draft wrote the settlement
		 *              into `current.key` itself, which left the block naming one record in
		 *              `current` while `implicit` described another. The browser prefers
		 *              `settlementKey` and falls back to `current.key` — deliberately the
		 *              OPPOSITE of #334's storage-key rule, which must refuse rather than fall
		 *              back (see {@see self::current_location_record()}).
		 *
		 * @since 2.0.11 Publishes `settlementCenter` — that settlement's `[ lat, lon ]` or `null`
		 *               (#1432), the map's fallback centre when its geocoder gives no answer.
		 * @since 2.0.12 Publishes the settlement's display name/type for the stale-key guard (#1449).
		 *
		 * @return array{current: array{key: string}, settlementKey: string, settlementName: string, settlementType: string, settlementCenter: array{0: float, 1: float}|null, implicit: bool}|null
		 */
		protected function location_config_block(): ?array {
			if ( null === $this->plugin || ! $this->plugin->get_location_service()->is_active() ) {
				return null;
			}

			$service  = $this->plugin->get_location_service();
			$customer = $service->get_customer_record();

			$settlement = $service->get_customer_record_at( Location_Record::LEVEL_SETTLEMENT );
			$component  = null !== $settlement ? $settlement->settlement() : null;

			return [
				// `current` still means EXACTLY what its name says — the customer's CURRENT
				// record — and `implicit` describes that same record. An earlier draft of
				// #336 wrote the settlement key in here instead, which made the block
				// self-contradictory (`current.key` naming one record while `implicit`
				// described another) and broke the field's contract for every other reader.
				'current'          => [
					'key' => null !== $customer ? $customer['record']->key() : '',
				],
				// The map's addressing locality rides in its OWN field, mirroring the
				// `settlementKey` detail on `location-cascade.js`'s `woodev_location_applied`
				// event exactly, so browser and page-load config speak one vocabulary.
				// `''` when the chain holds no settlement — `pickup-mount.js` then falls back
				// to `current.key`, which is the fallback #336 exists to preserve (a customer
				// who typed an address without picking a settlement must still see points).
				'settlementKey'    => null !== $settlement ? $settlement->key() : '',
				// #1449: the browser can use this key only while the visible city still
				// names this settlement. Keep the comparison data beside the key;
				// `current` and `chain` intentionally carry keys only.
				'settlementName'   => is_array( $component ) ? (string) $component['name'] : '',
				'settlementType'   => is_array( $component ) ? (string) $component['type'] : '',
				// What the map centres on when its own geocoder gives no answer (#1432).
				'settlementCenter' => self::record_center( $settlement ),
				'implicit'         => null !== $customer && (bool) $customer['implicit'],
			];
		}

		/**
		 * The `[ lat, lon ]` of the customer's chosen settlement, read live — what the pickup map
		 * centres on when its geocoder gives no answer (#1432, #2211). The classic checkout gets it
		 * in {@see self::location_config_block()}; the block checkout asks for it with every cart.
		 *
		 * @since 2.1.40
		 *
		 * @return array{0: float, 1: float}|null `null` when the location layer is not wired or not
		 *                                         active, or the settlement record lacks the pair.
		 */
		public function get_settlement_center(): ?array {
			if ( null === $this->plugin || ! $this->plugin->get_location_service()->is_active() ) {
				return null;
			}

			return self::record_center(
				$this->plugin->get_location_service()->get_customer_record_at( Location_Record::LEVEL_SETTLEMENT )
			);
		}

		/**
		 * A location record's coordinates, never half of them.
		 *
		 * @since 2.1.40
		 *
		 * @param Location_Record|null $record The record, if there is one.
		 *
		 * @return array{0: float, 1: float}|null
		 */
		private static function record_center( ?Location_Record $record ): ?array {
			if ( null === $record || null === $record->lat() || null === $record->lon() ) {
				return null;
			}

			return [ $record->lat(), $record->lon() ];
		}

		/**
		 * Constructs this handler's {@see Pickup_Selection} mechanism, or `null` when
		 * the plugin has not wired {@see self::$selection_scope}.
		 *
		 * `protected`, not inlined into {@see self::remember_selection()} /
		 * {@see self::restore_selection()} — the same test-seam reason every other
		 * accessor on this class is `protected`: a probe substitutes a
		 * {@see Pickup_Selection} backed by a fake session, without `WC()` needing to
		 * be a real function in the unit-test process.
		 *
		 * @since 2.0.2
		 *
		 * @return Pickup_Selection|null
		 */
		protected function selection(): ?Pickup_Selection {
			if ( null === $this->selection_scope ) {
				return null;
			}

			return new Pickup_Selection( $this->selection_scope );
		}

		/**
		 * Returns the point remembered for a bare shipping method id.
		 *
		 * @since 2.0.15
		 * @param string $method_id Bare shipping method id.
		 * @return string|null
		 */
		public function selected_point_for_method( string $method_id ): ?string {
			$pair = $this->selection_pair_for_method( $method_id );
			if ( null === $pair || '' === $pair['locality'] ) {
				return null;
			}
			$selection = $this->selection();
			if ( null === $selection ) {
				return null;
			}
			return Selection_Scope::TYPE_ANY === $pair['type']
				? $selection->recall_latest( $pair['locality'] )
				: $selection->recall( $pair['locality'], $pair['type'] );
		}

		/**
		 * Handles `woodev_shipping_pickup_point_selected` — remembers a confirmed,
		 * allowed pickup-point selection (issue #176), address included (issue #274
		 * item 2).
		 *
		 * Fired by {@see \Woodev\Framework\Shipping\Rest_Api\Pickup_Controller::handle_select_request()}
		 * only once the FINAL, post-domain-filter verdict is `allowed === true`; a
		 * point the domain refuses through `woodev_shipping_pickup_point_selection`
		 * never reaches this method at all, so nothing here re-checks the verdict a
		 * second time.
		 *
		 * The action is global — every {@see Pickup_Handler} instance on the site
		 * listens on the SAME hook, since a site can run more than one pickup-capable
		 * shipping plugin — so the first real check is `$context['field_id']` against
		 * {@see self::$field_id}: a selection belonging to a different pickup field
		 * must not be remembered by this handler. `wc_load_cart()` bridges the
		 * cart/session the same way {@see self::current_cart_weight_grams()} does: this
		 * fires from a plain REST route, which WooCommerce does not initialize a
		 * cart/session for on its own.
		 *
		 * The address stored alongside the id is `$point`'s own `short_address` —
		 * already derived, once, at {@see Pickup_Point::from_array()}'s own boundary
		 * (issue #263) — never re-derived here with a second fallback expression. No
		 * extra carrier request: the full {@see Pickup_Point} is already sitting right
		 * here, exactly where the confirmed selection is remembered.
		 *
		 * @internal
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Also remembers the point's address (issue #274 item 2).
		 *
		 * @param Pickup_Point         $point   The confirmed point.
		 * @param array<string, mixed> $context Same shape documented on the
		 *                                      `woodev_shipping_pickup_point_selection`
		 *                                      filter; only `field_id` is read here.
		 *
		 * @return void
		 */
		public function remember_selection( Pickup_Point $point, array $context ): void {
			$scope     = $this->selection_scope;
			$selection = $this->selection();

			if ( null === $scope || null === $selection ) {
				return;
			}

			if ( ! isset( $context['field_id'] ) || $this->field_id !== $context['field_id'] ) {
				return;
			}

			if ( ! $this->wc_cart() && $this->wc_load_cart_available() ) {
				$this->load_wc_cart();
			}

			$point_data = $point->to_array();
			$type       = $point_data['type']['code'] ?? '';

			if ( ! is_string( $type ) || '' === $type ) {
				return;
			}

			$address = $point_data['short_address'] ?? '';
			$address = is_string( $address ) ? $address : '';

			$selection->remember( $scope->locality_for_point( $point ), $type, $point->get_id(), $address );
		}

		/**
		 * Handles `woocommerce_checkout_get_value` — restores a remembered pickup-point
		 * selection into this handler's own field (issue #176).
		 *
		 * Answers ONLY for {@see self::$field_id}; every other field's `$value` is
		 * returned untouched, or this filter would short-circuit every other field on
		 * the checkout. WooCommerce already checks `$_POST` before ever calling this
		 * filter, so a failed checkout submit still re-renders what the customer
		 * posted, never a stale session value (spec §5's closing note).
		 *
		 * The (locality, type) resolution itself — spec §5's gate — lives in
		 * {@see self::current_selection_pair()}, shared with {@see self::get_js_config()}'s
		 * own {@see self::resolve_chosen_address()} (issue #274 item 2). Sharing the gate alone
		 * is NOT what keeps the id and the address in agreement, though (issue #308 item 3):
		 * this method never sees `$_POST` — WooCommerce already resolved it above, before this
		 * filter ever ran — while {@see self::resolve_chosen_address()} is called from
		 * {@see self::get_js_config()} on every page load, `$_POST` included, and has to check
		 * it itself. That method's own docblock is where the actual agreement is proven.
		 *
		 * @internal
		 *
		 * @since 2.0.2
		 *
		 * @param mixed  $value The value WooCommerce would otherwise return.
		 * @param string $key   The checkout field id being resolved.
		 *
		 * @return mixed
		 */
		public function restore_selection( $value, string $key ) {
			if ( $this->field_id !== $key ) {
				return $value;
			}

			$selection = $this->selection();

			if ( null === $selection ) {
				return $value;
			}

			$pair = $this->current_selection_pair();

			if ( null === $pair ) {
				return $value;
			}

			$point_id = $this->recall_for_pair( $selection, $pair );

			return null !== $point_id ? $point_id : $value;
		}

		/**
		 * Resolves the (locality, type) pair for the CURRENTLY chosen shipping method —
		 * spec §5's gate, factored out so {@see self::restore_selection()} (which
		 * recalls the point id) and {@see self::resolve_chosen_address()} (issue #274
		 * item 2, which recalls the address) read it identically. Implements, in order:
		 *
		 * 1. {@see Selection_Scope::type_for_method()} IS the gate — no separate check
		 *    of which methods "require pickup" exists here, deliberately: that list is
		 *    already declared twice elsewhere by the plugin (`Pickup_Field::create()`,
		 *    `Checkout_Handler::set_requires_pickup_methods()`), and a third copy here
		 *    would only drift from them.
		 * 2. `null` → nothing is currently chosen; returns `null`.
		 * 3. otherwise → `[ 'locality' => …, 'type' => … ]`, `type` possibly
		 *    {@see Selection_Scope::TYPE_ANY}.
		 *
		 * The chosen shipping method is read and normalized the same way
		 * {@see self::rest_shipping_method()} does — `WC()->session`'s own record,
		 * `:instance_id` suffix stripped — replicated rather than shared, since that
		 * method's own docblock documents it as consumed only by
		 * {@see \Woodev\Framework\Shipping\Rest_Api\Pickup_Controller}'s domain seam. The
		 * gate itself is {@see self::selection_pair_for_method()}, which the Store API path
		 * calls with the method read from the ORDER instead.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Reconciles `type_for_method()` against
		 *              {@see \Woodev\Framework\Shipping\Checkout\Checkout_Config::pickup_method_ids()}
		 *              (issue #709).
		 *
		 * @return array{locality: string, type: string}|null `null` when no scope is
		 *                                                     wired, or the chosen
		 *                                                     shipping method carries
		 *                                                     no pickup type.
		 */
		protected function current_selection_pair(): ?array {
			if ( null === $this->selection_scope ) {
				return null;
			}

			$chosen = $this->wc_session_chosen_shipping_methods();
			$method = ( is_array( $chosen ) && isset( $chosen[0] ) && is_scalar( $chosen[0] ) )
				? explode( ':', (string) wc_clean( (string) $chosen[0] ) )[0]
				: '';

			return $this->selection_pair_for_method( $method );
		}

		/**
		 * The gate of {@see self::current_selection_pair()} for an explicit method id: asks the
		 * scope whether the method carries a pickup type, reconciles that answer against the
		 * framework's own pickup-method list, and pairs the type with the scope's current
		 * locality.
		 *
		 * @since 2.0.2
		 *
		 * @param string $method Bare shipping-method id (no `:instance_id` suffix), or `''`.
		 *
		 * @return array{locality: string, type: string}|null `null` when no scope is wired or the
		 *                                                     method carries no pickup type.
		 */
		private function selection_pair_for_method( string $method ): ?array {
			$scope = $this->selection_scope;

			if ( null === $scope ) {
				return null;
			}

			$type = $scope->type_for_method( $method );

			self::reconcile_pickup_scope( $method, null !== $type );

			if ( null === $type ) {
				return null;
			}

			return [
				'locality' => $scope->current_locality(),
				'type'     => $type,
			];
		}

		/**
		 * Recalls the point id remembered for a resolved (locality, type) pair — an exact
		 * `type` recalls that type's entry, {@see Selection_Scope::TYPE_ANY} the most recent
		 * one in the locality. Shared by {@see self::restore_selection()} and the Store API
		 * path so both resolve "the remembered point" identically.
		 *
		 * @since 2.0.2
		 *
		 * @param Pickup_Selection                      $selection the selection map.
		 * @param array{locality: string, type: string} $pair      the resolved pair.
		 *
		 * @return string|null `null` when nothing is remembered.
		 */
		private function recall_for_pair( Pickup_Selection $selection, array $pair ): ?string {
			return Selection_Scope::TYPE_ANY === $pair['type']
				? $selection->recall_latest( $pair['locality'] )
				: $selection->recall( $pair['locality'], $pair['type'] );
		}

		/**
		 * The pickup point remembered in the session for an EXPLICIT shipping method, with the
		 * (locality, type) pair it was remembered under.
		 *
		 * The public read of the same gate {@see self::restore_selection()} and the Store API path
		 * use ({@see self::selection_pair_for_method()} + {@see self::recall_for_pair()}), for a
		 * caller that already knows WHICH method it is rating — the rate cache keys on this, so a
		 * price that depends on the chosen point is never served for another point (#958). The
		 * method is passed in, never read from `chosen_shipping_methods[0]`: while rating, the
		 * cart may be calculating a method other than the one the customer has chosen.
		 *
		 * @since 2.0.2
		 *
		 * @param string $method_id Bare shipping-method id (no `:instance_id` suffix).
		 *
		 * @return array{locality: string, type: string, point_id: string}|null `null` when no
		 *         scope is wired or the method carries no pickup type for this plugin; `point_id`
		 *         is `''` when nothing is remembered (also the case in admin, with no WC session —
		 *         unless the calculation runs inside {@see self::with_request_selected_point()}, which
		 *         names the point explicitly, @since 2.0.7).
		 */
		public function get_selected_point_for_method( string $method_id ): ?array {
			$selection = $this->selection();

			if ( null === $selection ) {
				return null;
			}

			$pair = $this->selection_pair_for_method( $method_id );

			if ( null === $pair ) {
				return null;
			}

			// #1163: a calculation that was told which point to price for answers with it (admin, no session).
			if ( null !== $this->request_point && $this->request_point['method_id'] === $method_id ) {
				return [
					'locality' => $pair['locality'],
					'type'     => $pair['type'],
					'point_id' => $this->request_point['point_id'],
				];
			}

			return [
				'locality' => $pair['locality'],
				'type'     => $pair['type'],
				'point_id' => (string) $this->recall_for_pair( $selection, $pair ),
			];
		}

		/**
		 * Runs `$calculation` with `$point_id` as the point {@see self::get_selected_point_for_method()}
		 * answers for `$method_id` — the admin order wizard's way to price a pickup tariff for the point the
		 * manager chose, with no WooCommerce session (#1163). The override is request-scoped: when the calculation
		 * ends, however it ends, the enclosing override (or none) is restored, and nothing is written to a session.
		 *
		 * @since 2.0.7
		 *
		 * @param string   $method_id   Bare shipping-method id (no `:instance_id` suffix).
		 * @param string   $point_id    Carrier point id the manager chose.
		 * @param callable $calculation The calculation; its return value is returned.
		 *
		 * @return mixed
		 */
		public function with_request_selected_point( string $method_id, string $point_id, callable $calculation ) {
			$previous            = $this->request_point;
			$this->request_point = [
				'method_id' => $method_id,
				'point_id'  => $point_id,
			];

			try {
				return $calculation();
			} finally {
				$this->request_point = $previous;
			}
		}

		/**
		 * Whether `$point_id` may be priced for `$method_id`: the same acceptance check the order wizard's
		 * step ⑤ runs through the admin point route ({@see Pickup_Selection_Service::check()} — weight, cells,
		 * cash on delivery), plus the one the route cannot make without a method — the point is of the type
		 * the method carries ({@see Selection_Scope::type_for_method()}).
		 *
		 * @since 2.0.7
		 *
		 * @param string $method_id      Bare shipping-method id (no `:instance_id` suffix).
		 * @param string $point_id       Carrier point id the manager chose.
		 * @param string $payment_method Gateway id the order will be paid with, `''` while none is chosen.
		 * @param int    $weight         The package weight in GRAMS, 0 when unknown.
		 *
		 * @return string|null `null` when the point is acceptable, else the reason it is not.
		 */
		public function refuse_request_point( string $method_id, string $point_id, string $payment_method, int $weight ): ?string {
			$type = null === $this->selection_scope ? null : $this->selection_scope->type_for_method( $method_id );

			if ( null === $type ) {
				return self::default_blocked_message();
			}

			try {
				$point = $this->fetch_point( $point_id, false );
			} catch ( \Throwable $e ) {
				return self::point_unavailable_message();
			}

			if ( null === $point || ( Selection_Scope::TYPE_ANY !== $type && $point->to_array()['type']['code'] !== $type ) ) {
				return self::point_unavailable_message();
			}

			$verdict = Pickup_Selection_Service::check( $point, $payment_method, $weight );

			return $verdict['allowed'] ? null : ( $verdict['reason'] ?? self::default_blocked_message() );
		}

		/**
		 * Reconciles {@see Selection_Scope::type_for_method()} — the one pickup
		 * declaration that cannot be derived from
		 * {@see \Woodev\Framework\Shipping\Shipping_Method::is_pickup_shipping()} — against
		 * the framework's single source of truth for the other three (issue #709).
		 *
		 * ONE DIRECTION ONLY, DELIBERATELY: fires only when the scope CLAIMS a type for
		 * this method (`$scope_says_pickup` true) but the truth says the method is not a
		 * pickup method at all. The other direction — truth says pickup, this scope says
		 * `null` — is NOT checked, because `WC()->shipping()->get_shipping_methods()` (and
		 * therefore `pickup_method_ids()`) spans EVERY active plugin's methods, while a
		 * single `Selection_Scope` instance only ever speaks for its own plugin's methods;
		 * `null` for a foreign plugin's pickup method is correct, not a divergence. A scope
		 * claiming involvement with a method the truth disowns has no such excuse — that
		 * combination is always this scope's own contradiction.
		 *
		 * Gated on `WP_DEBUG`; skipped for `''`, which the {@see Selection_Scope} interface
		 * itself defines as "unknown", never a real method choice worth reconciling
		 * against. Reconciled AT MOST ONCE PER METHOD ID — never once per request — because
		 * the check above is per-method AND per-scope by its own nature: a process-wide
		 * flag would let only the first method checked in a request ever be reconciled,
		 * silently skipping every other method (issue #749; same defect class as issue
		 * #736). The gate ({@see self::$pickup_scope_reconciled}) is consumed only once
		 * `$scope_says_pickup` is true, so a call where the scope has no opinion on this
		 * method leaves the gate open for a later call that does.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Gate corrected to be keyed per method id and consumed only once
		 *              the scope has an opinion, rather than a bare once-per-request bool
		 *              spent on the first call regardless of what it claimed (issue #749).
		 *
		 * @param string $method_id         Bare shipping-method id (no `:instance_id` suffix).
		 * @param bool   $scope_says_pickup Whether `type_for_method()` answered non-null.
		 *
		 * @return void
		 */
		private static function reconcile_pickup_scope( string $method_id, bool $scope_says_pickup ): void {
			if ( '' === $method_id || ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
				return;
			}

			if ( ! empty( self::$pickup_scope_reconciled[ $method_id ] ) ) {
				return;
			}

			if ( ! $scope_says_pickup ) {
				return;
			}

			self::$pickup_scope_reconciled[ $method_id ] = true;

			$truth_says_pickup = in_array(
				$method_id,
				\Woodev\Framework\Shipping\Checkout\Checkout_Config::pickup_method_ids(),
				true
			);

			if ( $truth_says_pickup ) {
				return;
			}

			_doing_it_wrong(
				'Woodev\\Framework\\Shipping\\Pickup\\Selection_Scope::type_for_method',
				sprintf(
					/* translators: %s: shipping method id */
					'Selection_Scope::type_for_method() names shipping method "%s" as a pickup method (issue #709), but Shipping_Method::is_pickup_shipping() says it is not. A point chosen under this method may be restored for a method that no longer hides its address fields, or never asked for a point at all.',
					$method_id
				),
				'2.0.2'
			);
		}

		/**
		 * Resolves the address to show alongside the checkout trigger for the
		 * CURRENTLY remembered pickup-point selection (issue #274 item 2) — the address
		 * counterpart to {@see self::restore_selection()}'s point id, read through the
		 * SAME {@see self::current_selection_pair()} gate so the two never disagree on
		 * which (locality, type) "current" means.
		 *
		 * That gate alone is not enough to keep the address describing the same POINT the id
		 * path shows, though (issue #308 item 3 — adversarial review of #274). WooCommerce
		 * checks `$_POST` for the field's value BEFORE ever calling
		 * {@see self::restore_selection()}'s `woocommerce_checkout_get_value` filter (see that
		 * method's own docblock and gotcha `custom-checkout-field-is-empty-on-reload-by-
		 * construction`): after a failed checkout submit, the id the browser actually shows is
		 * the POSTED one, not whatever this handler's session happens to hold for the pair — the
		 * session can be stale (a second tab completed a different order and called
		 * {@see self::handle_checkout_order_processed()}'s `forget_all()` since this tab last
		 * posted) or simply describe a different point. This method therefore mirrors that same
		 * `$_POST` precedence: when the field was actually posted (WooCommerce's own `!empty()`
		 * check — an explicitly empty post is treated as "nothing posted", matching
		 * {@see self::posted_field_value()}), the remembered address is only used when it belongs
		 * to the SAME id the browser is about to show; otherwise nothing is known about the
		 * posted point's address, and `''` is returned rather than a stale or unrelated one.
		 *
		 * Reads from the SAME session-backed map {@see Pickup_Selection::remember()}
		 * writes at confirmation time. A selection remembered before this feature
		 * shipped (id only, no address — a mixed-fleet site running an older framework
		 * version until every plugin upgrades) degrades to `''` here, exactly like "no
		 * scope wired" and "nothing remembered yet" — the browser then shows the
		 * trigger label alone, never a blank address block.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Considers `$_POST` so the address can never describe a different point
		 *              than the id WooCommerce is about to show (issue #308 item 3).
		 *
		 * @return string The remembered address, or `''` when nothing is remembered (or the
		 *                remembered address does not belong to the posted id, or selection
		 *                persistence is not wired for this handler).
		 */

		/**
		 * The whole remembered-selection map for the CURRENTLY chosen shipping method, as
		 * `locality => [ 'id' => …, 'address' => … ]` (issue #349).
		 *
		 * Resolved through the same {@see self::current_selection_pair()} gate
		 * {@see self::restore_selection()} and {@see self::resolve_chosen_address()} use — only
		 * its TYPE half, since the locality half is exactly what this method varies. So an entry
		 * here answers with the same id those two would answer with, were the customer standing
		 * in that locality; the browser can therefore restore a selection without the page
		 * having to be rendered again for it.
		 *
		 * `$_POST` is deliberately NOT consulted, unlike {@see self::resolve_chosen_address()}:
		 * that method describes what WooCommerce is about to SHOW for the current locality and
		 * must agree with the posted id, while this one describes what is REMEMBERED for
		 * localities the customer is not currently in — a posted id says nothing about those.
		 *
		 * Empty array when no selection scope is wired, or no shipping method with a pickup type
		 * is chosen: both mean there is nothing this handler could restore, and the browser then
		 * keeps its existing "clear on locality change" behaviour unchanged.
		 *
		 * @since 2.0.2
		 *
		 * @return array<string, array{id: string, address: string}>
		 */
		protected function resolve_remembered_selections(): array {
			$selection = $this->selection();

			if ( null === $selection ) {
				return [];
			}

			$pair = $this->current_selection_pair();

			if ( null === $pair ) {
				return [];
			}

			return $selection->recall_all( $pair['type'] );
		}

		protected function resolve_chosen_address(): string {
			$selection = $this->selection();

			if ( null === $selection ) {
				return '';
			}

			$pair = $this->current_selection_pair();

			if ( null === $pair ) {
				return '';
			}

			$remembered_id = Selection_Scope::TYPE_ANY === $pair['type']
				? $selection->recall_latest( $pair['locality'] )
				: $selection->recall( $pair['locality'], $pair['type'] );

			$address = Selection_Scope::TYPE_ANY === $pair['type']
				? $selection->recall_latest_address( $pair['locality'] )
				: $selection->recall_address( $pair['locality'], $pair['type'] );

			$posted_id = $this->posted_field_value();

			// `$_POST` wins over the session for which id WooCommerce is about to show — see this
			// method's own docblock. The remembered address only ever describes `$remembered_id`,
			// so it is used ONLY when the posted id agrees with it; a posted id this handler has
			// no address for renders no address at all, never a mismatched one.
			if ( '' !== $posted_id ) {
				return $posted_id === $remembered_id && null !== $address ? $address : '';
			}

			return null !== $address ? $address : '';
		}

		/**
		 * Handles `woocommerce_after_checkout_validation` — the server-side constraint re-check.
		 *
		 * A blank posted field value means nothing is our concern here — see the class
		 * docblock's "does NOT re-implement a pickup point is required" note. A field the form
		 * did not post AT ALL is read from the session instead, see {@see self::checkout_point_id()}.
		 *
		 * Reads the payment method via {@see self::checkout_payment_method()}, NOT
		 * {@see self::rest_payment_method()} — the latter's session fallback is a
		 * REST-only best-effort for a GET request that never posts anything; here, on the
		 * checkout POST itself, an absent value IS the answer and must not be overridden
		 * by a stale session entry. See {@see self::checkout_payment_method()}'s own
		 * docblock for why. The SHIPPING method is different: it is the one the order is placed
		 * with, after WooCommerce recalculated the rates ({@see Checkout_Handler::placed_method_id()}).
		 *
		 * @internal
		 *
		 * @since 2.0.2
		 * @since 2.1.38 Hooked on `woocommerce_after_checkout_validation` instead of
		 *              `woocommerce_checkout_process`, and checks against the method the order is
		 *              placed with (#1825).
		 *
		 * @return void
		 */
		public function handle_checkout_process(): void {
			$point_id = $this->checkout_point_id();

			if ( '' === $point_id ) {
				return;
			}

			// A point posted while ANOTHER carrier's method (or none of ours) is chosen is stale —
			// the slot of a carrier the customer left. It is neither checked nor kept.
			if ( null !== $this->selection_scope && ! $this->owns_pickup_method( Checkout_Handler::placed_method_id() ) ) {
				return;
			}

			$this->validate_posted_point(
				$point_id,
				$this->checkout_payment_method(),
				$this->current_cart_weight_grams()
			);
		}

		/**
		 * Handles `woocommerce_checkout_order_processed` — persists the full normalized
		 * point alongside the id §8 already saved, when the owning plugin has wired
		 * full-point persistence.
		 *
		 * Skips ENTIRELY when {@see self::$order_handler} or
		 * {@see self::$point_field_logical} is absent (see {@see self::__construct()}) —
		 * the framework must not coin an installed-site order-meta key of its own; the
		 * plugin-supplied key map on {@see Shipping_Order_Handler} is the only sanctioned
		 * destination (see
		 * {@see Shipping_Order_Handler::store_pickup_point()}). The id itself is already
		 * persisted by §8 regardless, so a plugin that has not wired this loses nothing
		 * beyond the extra copy.
		 *
		 * Re-reads the field value from `$_POST` directly (rather than trusting
		 * `$posted_data`; see {@see self::checkout_point_id()} for the session fallback), mirroring
		 * {@see \Woodev\Framework\Shipping\Checkout\Checkout_Handler::handle_checkout_order_processed()}'s
		 * own convention, and hands it to {@see self::persist_full_point()} — the
		 * persistence core the Store API path and the admin order editor share. A blank
		 * value, an unknown point, or any thrown `\Throwable` while re-fetching are all
		 * degraded-but-safe: this method only ever adds to the id §8 already persisted and
		 * never blocks or (re-)throws after the order exists — see the class docblock for
		 * why an uncaught throw here is strictly worse than one on
		 * `woocommerce_after_checkout_validation` (the order row is already committed, and later
		 * priority callbacks on this same hook — including other plugins' — never run).
		 *
		 * @internal
		 *
		 * @since 2.0.2
		 *
		 * @param int                  $order_id    the created order id (unused; see above).
		 * @param array<string, mixed> $posted_data the posted checkout data (unused; see above).
		 * @param \WC_Order            $order       the created, saved order.
		 *
		 * @return void
		 */
		public function handle_checkout_order_processed( int $order_id, array $posted_data, \WC_Order $order ): void {
			// Resolved BEFORE the map is emptied: the session is where a point the form never posted lives (#1556).
			$point_id = $this->checkout_point_id();

			$this->forget_remembered_selections();

			// The posted value of this slot is persisted only for an order placed with one of this
			// carrier's methods: after CDEK → Yandex → CDEK the Yandex slot still posts its point,
			// and storing it would put the Yandex keys on a CDEK order (#1260).
			if ( null !== $this->selection_scope && ! $this->owns_pickup_method( self::order_shipping_method( $order ) ) ) {
				return;
			}

			$this->persist_full_point( $order, $point_id, true );

			// Only an order proven to be placed with this carrier's pickup method moves to the point:
			// without a scope a stale slot could put a point's address on a courier order.
			if ( null !== $this->selection_scope ) {
				// WooCommerce has already ANDed the checkbox with «force shipping to billing».
				$this->write_point_destination( $order, $point_id, ! empty( $posted_data['ship_to_different_address'] ), true );
			}
		}

		/**
		 * The point id a classic checkout submit carries — the single resolution both
		 * {@see self::handle_checkout_process()} and {@see self::handle_checkout_order_processed()}
		 * read, so the check and the save never disagree (#1556).
		 *
		 * A posted key is the buyer's answer, EMPTY INCLUDED, and is never overridden by a stale
		 * session entry. Only a key the form did not post at all falls back to the session, as
		 * {@see self::remembered_point_for_submitted_method()} resolves it.
		 *
		 * @since 2.0.23
		 *
		 * @return string the point id, or `''` when nothing was posted and nothing applies.
		 */
		private function checkout_point_id(): string {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WC verifies the nonce before its checkout hooks fire.
			if ( array_key_exists( $this->field_id, $_POST ) ) {
				return $this->posted_field_value();
			}

			return $this->remembered_point_for_submitted_method();
		}

		/**
		 * The point remembered in the session for the method the classic checkout submit places the
		 * order with ({@see Checkout_Handler::placed_method_id()}).
		 *
		 * Answers only when that method is one this handler's carrier serves with a pickup point
		 * ({@see self::owns_pickup_method()}); the recall is keyed by the current locality and the
		 * method's pickup type, so a point from another locality or type is never returned.
		 * Resolved once per request, see {@see self::$checkout_fallback_point}.
		 *
		 * @since 2.0.23
		 *
		 * @return string the point id, or `''` when nothing is remembered or the method is not ours.
		 */
		private function remembered_point_for_submitted_method(): string {
			if ( null !== $this->checkout_fallback_point ) {
				return $this->checkout_fallback_point;
			}

			$this->checkout_fallback_point = '';

			$selection = $this->selection();
			$method    = Checkout_Handler::placed_method_id();
			$pair      = ( null !== $selection && '' !== $method ) ? $this->selection_pair_for_method( $method ) : null;

			if ( null !== $pair ) {
				$this->checkout_fallback_point = (string) $this->recall_for_pair( $selection, $pair );
			}

			return $this->checkout_fallback_point;
		}

		/**
		 * Filters `woodev_shipping_checkout_posted_data` — adds the point remembered in the
		 * session under this handler's own field id when the classic form did not post it, so
		 * {@see \Woodev\Framework\Shipping\Checkout\Checkout_Handler} validates and saves the
		 * same point this handler does (#1556).
		 *
		 * Every other key is passed through untouched, as the filter is global and every plugin's
		 * pickup handler sits on it.
		 *
		 * @internal
		 *
		 * @since 2.0.23
		 *
		 * @param mixed $posted raw values keyed by field id.
		 *
		 * @return mixed `$posted`, with this handler's field added when it was not posted and a
		 *               point is remembered for the chosen method.
		 */
		public function contribute_checkout_posted_data( $posted ) {
			if ( ! is_array( $posted ) || array_key_exists( $this->field_id, $posted ) ) {
				return $posted;
			}

			$point_id = $this->remembered_point_for_submitted_method();

			if ( '' !== $point_id ) {
				$posted[ $this->field_id ] = $point_id;
			}

			return $posted;
		}

		/**
		 * Handles `woocommerce_store_api_checkout_order_processed` — the block checkout's
		 * counterpart to {@see self::handle_checkout_order_processed()} (#963).
		 *
		 * The block checkout posts no hidden field: the point the customer confirmed through
		 * the REST `select` route lives only in the session's selection map. It is recalled
		 * for the method the order was actually placed with, persisted through the same core
		 * as the classic path, and only THEN is the map cleared.
		 *
		 * Registered at priority 20 so it runs after every plugin's
		 * {@see \Woodev\Framework\Shipping\Checkout\Checkout_Handler::handle_store_api_order_processed()}
		 * (priority 10), which reads the same remembered point through
		 * {@see self::contribute_store_api_posted_data()} — clearing the map first would
		 * hand that handler an empty selection.
		 *
		 * The CONFIRMATION the point was placed with outlives that clear (SP-11 C-3, #1090): a
		 * payment retry reuses the order after the map is empty, and has to be checked against
		 * the full rate and the destination the point was confirmed for — the id on the order
		 * says neither ({@see self::store_api_placed_confirmation()}). A retry itself remembers
		 * nothing new, so what the first attempt kept stays as it is.
		 *
		 * @internal
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order $order the created order.
		 *
		 * @return void
		 */
		public function handle_store_api_order_processed( \WC_Order $order ): void {
			$point_id     = $this->remembered_point_id_for_order( $order );
			$selection    = $this->selection();
			$pair         = $this->selection_pair_for_method( self::order_shipping_method( $order ) );
			$confirmation = null !== $selection && null !== $pair && '' !== $point_id
				? $selection->recall_confirmation( $pair['locality'], $point_id )
				: null;

			$this->forget_remembered_selections();

			if ( null !== $selection && null !== $confirmation ) {
				$selection->remember_placed( (int) $order->get_id(), $confirmation );
			}

			$this->persist_full_point( $order, $point_id, true );

			// A payment retry remembers nothing new, yet WooCommerce rewrote the order's address from the
			// customer's: the point the order already carries is still where it goes.
			if ( '' === $point_id && null !== $pair ) {
				$point_id = $this->persisted_point_id( $order );
			}

			// The block checkout never replaces the city: it is the buyer's confirmed locality
			// ({@see self::store_api_replacement_address()}). Its address form is the shipping one.
			if ( null !== $pair ) {
				$this->write_point_destination( $order, $point_id, true, false );
			}
		}

		/**
		 * Filters `woodev_shipping_store_api_posted_data` — adds the point remembered in the
		 * session under this handler's own checkout field id, so a Store API order reaches
		 * {@see \Woodev\Framework\Shipping\Checkout\Checkout_Handler} with the same
		 * "posted" point id a classic checkout order carries (#963).
		 *
		 * Only adds when a point is remembered for the method the order was placed with and
		 * nothing else already supplied the field; every other key is passed through
		 * untouched, as the filter is global and every plugin's pickup handler sits on it.
		 *
		 * On a payment retry nothing is remembered any more — the first attempt's
		 * {@see self::handle_store_api_order_processed()} cleared the map — and the point the
		 * order already carries is contributed instead, for the method this handler owns. The
		 * pre-payment validation has re-checked that same point in the same request
		 * ({@see Store_Api_Pickup::validate_order()}).
		 *
		 * @internal
		 *
		 * @since 2.0.2
		 *
		 * @param mixed     $posted raw values keyed by field id.
		 * @param \WC_Order $order  the created order.
		 *
		 * @return mixed `$posted`, with this handler's field added when a point is remembered
		 *               or, on a retry, stored on the order.
		 */
		public function contribute_store_api_posted_data( $posted, \WC_Order $order ) {
			if ( ! is_array( $posted ) || isset( $posted[ $this->field_id ] ) ) {
				return $posted;
			}

			$point_id = $this->remembered_point_id_for_order( $order );

			// A payment retry (SP-11 C-3, #1090): the first attempt's writer emptied the session's
			// memory, and the order itself carries the point it was placed with. Without this the
			// field resolves to '' and the retry writes that blank over the stored id.
			if ( '' === $point_id && $this->owns_store_api_rate( self::order_shipping_method( $order ) ) ) {
				$point_id = $this->persisted_point_id( $order );
			}

			if ( '' !== $point_id ) {
				$posted[ $this->field_id ] = $point_id;
			}

			return $posted;
		}

		/**
		 * The persistence core for the full pickup point: re-fetches `$point_id` from the
		 * carrier and stores its canonical array through the plugin's own key map.
		 *
		 * Takes the point id explicitly — the classic checkout reads it from `$_POST`, the
		 * block checkout from the session, the admin order editor from its payload — so the
		 * three share one write. No-op (and no carrier request) when the owning plugin has
		 * not wired full-point persistence, or `$point_id` is blank, or the carrier does not
		 * know the point. Never throws: a failing carrier lookup is logged, because the order
		 * already exists and an exception here would only strand it half-written.
		 *
		 * `store_pickup_point()` writes `to_array()` — the canonical, UNESCAPED
		 * representation — through the plugin's own logical→real key map. Order meta is data
		 * at rest that a later stage sends back to the carrier on export;
		 * `to_browser_array()` exists solely for the REST response and must never reach the
		 * database.
		 *
		 * @since 2.0.2
		 *
		 * @since 2.0.2 Card #1017: `$at_checkout` — the two checkout hooks pass `true` (the customer
		 *              waits for the re-fetch: the checkout budget), the admin order editor leaves
		 *              the default `false` (the `reference` timeout).
		 *
		 * @param \WC_Order $order       the order to store the point onto.
		 * @param string    $point_id    the carrier's id of the chosen point.
		 * @param bool      $at_checkout whether the call runs inside a checkout request.
		 *
		 * @return void
		 */
		public function persist_full_point( \WC_Order $order, string $point_id, bool $at_checkout = false ): void {
			if ( null === $this->order_handler || null === $this->point_field_logical ) {
				return;
			}

			if ( '' === $point_id ) {
				return;
			}

			try {
				$point = $this->fetch_point( $point_id, $at_checkout );
			} catch ( \Throwable $e ) {
				$this->log_carrier_failure( $e, 'order persistence re-fetch' );

				return;
			}

			if ( null === $point ) {
				return;
			}

			$this->order_handler->store_pickup_point( $order, $this->point_field_logical, $point );
		}

		/**
		 * The full point {@see self::persist_full_point()} stored on an order, while it still is the
		 * order's chosen one.
		 *
		 * A carrier may keep the scalar point id under the field id and the snapshot under a key of
		 * its own: the snapshot counts only while the two name the same point, so one left behind by
		 * an order since switched to a courier is not read.
		 *
		 * @since 2.1.41
		 *
		 * @param \WC_Order $order the order.
		 *
		 * @return array<string, mixed>|null null when persistence is not wired, nothing is stored, or it is stale.
		 */
		public function stored_pickup_point( \WC_Order $order ): ?array {
			if ( null === $this->order_handler || null === $this->point_field_logical ) {
				return null;
			}

			$point = $this->order_handler->get( $order, $this->point_field_logical );

			if ( ! is_array( $point ) || ! is_scalar( $point['id'] ?? null ) ) {
				return null;
			}

			return $this->persisted_point_id( $order ) === (string) $point['id'] ? $point : null;
		}

		/**
		 * Writes the chosen point's address into the order the checkout just placed, so the
		 * order, the e-mails and the carrier export name where the parcel goes whatever the
		 * «Подстановка адреса» setting says and whether the browser's replacement ran (#2230).
		 *
		 * The street line and the postcode, only where the point has them; the city (the town
		 * alone, as the browser writes it) only where `$with_city` allows and the settlement is
		 * not held to the buyer's own pick ({@see self::holds_settlement()}). A written street
		 * line clears `address_2`. The shipping address always; the billing address where the
		 * shop ships to the billing address, else only when the checkout's target is billing
		 * ({@see Address_Target}) AND it still is the same address as the shipping one — a
		 * distinct billing address is never overwritten. An order already holding these values
		 * is not saved again. Never throws: the order already exists.
		 *
		 * @since 2.1.41
		 *
		 * @param \WC_Order $order             the placed order.
		 * @param string    $point_id          the carrier's id of the chosen point.
		 * @param bool      $ship_to_different the checkout's «ship to a different address» answer.
		 * @param bool      $with_city         whether this checkout may replace the city at all.
		 *
		 * @return void
		 */
		private function write_point_destination( \WC_Order $order, string $point_id, bool $ship_to_different, bool $with_city ): void {
			if ( '' === $point_id ) {
				return;
			}

			try {
				// Memoized: the re-check and the full-point persistence asked for the same point.
				$point = $this->fetch_point( $point_id, true );

				if ( null === $point ) {
					return;
				}

				$country  = (string) ( $order->get_shipping_country() ? $order->get_shipping_country() : $order->get_billing_country() );
				$postcode = trim( $point->get_postal_code() );
				$fields   = [
					'address_1' => trim( $point->get_address_line() ),
					'postcode'  => '' !== $postcode ? wc_format_postcode( $postcode, $country ) : '',
				];

				if ( $with_city && ! $this->holds_settlement( $country ) ) {
					// «Town, Region» (CDEK, #2125): the city field holds the town alone.
					$fields['city'] = trim( explode( ',', $point->get_locality() )[0] );
				}

				$fields = array_filter( $fields, static fn( string $value ): bool => '' !== $value );

				// A returning buyer's flat or office is no part of the point's street.
				if ( isset( $fields['address_1'] ) ) {
					$fields['address_2'] = '';
				}

				// Where the shop ships to the billing address, billing IS the destination, whatever stale or
				// unset shipping fields hold. Elsewhere read BEFORE the writes: afterwards the two differ.
				$billing_follows = wc_ship_to_billing_address_only()
					|| ( 'billing' === Address_Target::resolve( $ship_to_different ) && self::billing_is_destination( $order ) );
				$changed         = false;

				foreach ( $fields as $key => $value ) {
					foreach ( $billing_follows ? [ 'shipping', 'billing' ] : [ 'shipping' ] as $type ) {
						if ( (string) $order->{"get_{$type}_{$key}"}() !== $value ) {
							$order->{"set_{$type}_{$key}"}( $value );
							$changed = true;
						}
					}
				}

				if ( $changed ) {
					$order->save();
				}
			} catch ( \Throwable $e ) {
				$this->log_carrier_failure( $e, 'order destination write' );
			}
		}

		/**
		 * Whether an order's billing address is the very address it ships to.
		 *
		 * @since 2.1.41
		 *
		 * @param \WC_Order $order the order.
		 *
		 * @return bool
		 */
		private static function billing_is_destination( \WC_Order $order ): bool {
			foreach ( [ 'country', 'state', 'city', 'postcode', 'address_1', 'address_2' ] as $key ) {
				if ( trim( (string) $order->{"get_billing_{$key}"}() ) !== trim( (string) $order->{"get_shipping_{$key}"}() ) ) {
					return false;
				}
			}

			return true;
		}

		/**
		 * Whether the settlement field is held to the buyer's own pick, so a point's spelling of
		 * the town must not replace it — the server twin of `holdsGuardedSettlement()` in
		 * `location-cascade.js` (#961): a country with a closed list of places, or the
		 * `ajax-select2` city with custom settlements off and a record picked
		 * ({@see Checkout_Handler::guard_custom_settlement()}).
		 *
		 * @since 2.1.41
		 *
		 * @param string $country ISO-3166 alpha-2 country of the destination.
		 *
		 * @return bool
		 */
		private function holds_settlement( string $country ): bool {
			if ( null === $this->plugin ) {
				return false;
			}

			$service = $this->plugin->get_location_service();

			if ( ! $service->is_active() ) {
				return false;
			}

			if ( $service->has_settlement_choices_for( $country ) ) {
				return true;
			}

			return ! $service->is_custom_settlement_allowed()
				&& Location_Provider_Registry::MODE_AJAX_SELECT2 === $service->get_field_mode_settlement()
				&& $service->is_level_chooser_available( Location_Record::LEVEL_SETTLEMENT, $country )
				&& null !== $service->get_customer_record_at( Location_Record::LEVEL_SETTLEMENT, $country );
		}

		/**
		 * Clears the WHOLE pickup-selection map on order creation — see spec §6's
		 * invalidation table (issue #176).
		 *
		 * Deliberately independent of full-point persistence: that is conditioned on
		 * `$order_handler`/`$point_field_logical`, which is orthogonal to whether selection
		 * persistence is wired at all. Tying the clear to it would silently skip clearing for
		 * every plugin that has not wired full-point persistence, leaving a stale selection to
		 * resurface on the NEXT cart. A missing {@see self::$selection_scope} makes
		 * {@see self::selection()} return null, and {@see Pickup_Selection::forget_all()} is
		 * itself a no-op without a live WC session — both already degrade safely.
		 *
		 * @since 2.0.2
		 *
		 * @return void
		 */
		private function forget_remembered_selections(): void {
			$selection = $this->selection();

			if ( null !== $selection ) {
				$selection->forget_all();
			}
		}

		/**
		 * The point id remembered in the session for the method a Store API order was placed
		 * with, or `''` when nothing is remembered, no selection scope is wired, or the order's
		 * method carries no pickup type for this plugin.
		 *
		 * The block checkout has no posted field, and `WC()->session`'s
		 * `chosen_shipping_methods` may already have moved on by the time an order exists, so
		 * the method is read from the ORDER — the same choice the customer paid for.
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order $order the created order.
		 *
		 * @return string
		 */
		private function remembered_point_id_for_order( \WC_Order $order ): string {
			$selection = $this->selection();

			if ( null === $selection ) {
				return '';
			}

			$pair = $this->selection_pair_for_method( self::order_shipping_method( $order ) );

			if ( null === $pair ) {
				return '';
			}

			return (string) $this->recall_for_pair( $selection, $pair );
		}

		/**
		 * The bare id of the method an order's first shipping line was placed with — the one
		 * delivery chain the framework supports — or `''`.
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order $order the order.
		 *
		 * @return string
		 */
		private static function order_shipping_method( \WC_Order $order ): string {
			foreach ( $order->get_items( 'shipping' ) as $item ) {
				if ( is_object( $item ) && method_exists( $item, 'get_method_id' ) ) {
					return (string) $item->get_method_id();
				}
			}

			return '';
		}

		/**
		 * Whether a shipping method is one this handler's carrier serves with a pickup point.
		 *
		 * Meaningful only with a selection scope wired — without one a handler cannot tell its
		 * methods apart, and its callers keep the behaviour they had before the scope existed.
		 *
		 * @since 2.0.2
		 *
		 * @param string $method_id bare shipping method id (no `:instance_id`), or `''`.
		 *
		 * @return bool
		 */
		private function owns_pickup_method( string $method_id ): bool {
			return '' !== $method_id && null !== $this->selection_pair_for_method( $method_id );
		}

		/**
		 * Every order-meta key this handler writes for a chosen point: the slot's own id and each
		 * key of the plugin's point map. What the checkout removes from an order whose buyer left
		 * this carrier ({@see \Woodev\Framework\Shipping\Order\Unchosen_Carrier_Cleaner}).
		 *
		 * @since 2.0.2
		 *
		 * @return string[]
		 */
		public function order_meta_keys(): array {
			return array_values(
				array_unique(
					array_merge(
						[ $this->field_id ],
						null !== $this->order_handler ? $this->order_handler->meta_keys() : []
					)
				)
			);
		}

		/**
		 * Logs a swallowed exception's real message.
		 *
		 * `protected`, not `private`, so a test subclass can override and silence it rather
		 * than letting a fake, credential-shaped carrier message reach real test stderr —
		 * mirrors
		 * {@see \Woodev\Framework\Shipping\Rest_Api\Pickup_Controller::log_carrier_failure()}.
		 * Accepts `\Throwable`, not just `\Woodev_API_Exception` (see the class docblock):
		 * {@see Point_Source::fetch_details()} is a plugin seam wrapping a live carrier
		 * SDK, so a `\TypeError`, a transport-library exception, or the plugin's own
		 * exception type all reach here too. The log line still tells a genuine carrier
		 * outage apart from an unexpected error — a merchant reading the log needs to know
		 * whether to blame the carrier or file a plugin bug.
		 *
		 * `$e->getMessage()` is routed through {@see \Woodev_API_Base::redact_secret_log_text()}
		 * before it is logged: whichever `\Throwable` this is, its message may never
		 * have passed through `Woodev_API_Base`'s own redaction at all — see that
		 * method's docblock for why this is defence in depth, not a guarantee (#585).
		 *
		 * @since 2.0.2
		 *
		 * @param \Throwable $e       the caught exception.
		 * @param string     $context short description of the failing call.
		 *
		 * @return void
		 */
		protected function log_carrier_failure( \Throwable $e, string $context ): void {
			$kind = $e instanceof \Woodev_API_Exception ? 'carrier outage' : 'unexpected error';

			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- diagnostic
			// for a carrier failure; the browser/customer only ever sees a generic notice.
			error_log(
				sprintf(
					'[woodev] pickup %s failed for plugin "%s" (%s): %s',
					$context,
					$this->plugin_id,
					$kind,
					\Woodev_API_Base::redact_secret_log_text( $e->getMessage(), [], true )
				)
			);
		}

		/**
		 * Adds a WooCommerce error notice when one is available.
		 *
		 * @since 2.0.2
		 *
		 * @param string $message the error message.
		 *
		 * @return void
		 */
		private function add_error( string $message ): void {
			if ( function_exists( 'wc_add_notice' ) ) {
				wc_add_notice( $message, 'error' );
			}
		}

		/**
		 * Default "blocked" message used only if a filtered {@see Constraint_Checker}
		 * verdict is blocked with a null reason (should not happen in practice, but
		 * `wc_add_notice()` must never receive an empty string).
		 *
		 * @since 2.0.2
		 *
		 * @return string
		 */
		private static function default_blocked_message(): string {
			return __(
				'This pickup point is not available for your order. Please choose another pickup point.',
				'woodev-plugin-framework'
			);
		}

		/**
		 * Message shown when the carrier authoritatively does not know the posted point.
		 *
		 * @since 2.0.2
		 *
		 * @return string
		 */
		private static function point_unavailable_message(): string {
			return __(
				'The chosen pickup point is no longer available. Please choose a pickup point again.',
				'woodev-plugin-framework'
			);
		}

		/**
		 * Message shown when a merchant's outage filter blocks checkout instead of
		 * allowing it through.
		 *
		 * @since 2.0.2
		 *
		 * @return string
		 */
		private static function outage_blocked_message(): string {
			return __(
				'Could not verify the pickup point. Please try placing your order again in a few minutes.',
				'woodev-plugin-framework'
			);
		}

		/**
		 * Builds the REST route the browser fetches pickup points from.
		 *
		 * Mirrors
		 * {@see \Woodev\Framework\Shipping\Rest_Api\Pickup_Controller::register_routes()}'s
		 * own plugin-segment derivation exactly, so the emitted URL always matches the
		 * ACTUALLY registered route.
		 *
		 * Despite the key name, this is the points COLLECTION url (`GET .../points`), not
		 * a root the client resolves further sub-paths against generically — the mount
		 * task concatenates `/{id}` onto it for the single-point detail route
		 * (`GET .../points/{id}`, see {@see Pickup_Controller::register_routes()}).
		 *
		 * @since 2.0.2
		 *
		 * @return string
		 */
		private function rest_root(): string {
			return rtrim( rest_url( 'woodev/v1' ), '/' ) . '/shipping/pickup/' . $this->plugin_segment() . '/points';
		}

		/**
		 * Sanitizes the plugin id into a route-safe segment, falling back to `shipping`.
		 *
		 * @since 2.0.2
		 *
		 * @return string
		 */
		private function plugin_segment(): string {
			$segment = preg_replace( '/[^\w-]/', '', $this->plugin_id );

			return '' !== (string) $segment ? (string) $segment : 'shipping';
		}

		/**
		 * Returns a JS-identifier-safe version of the plugin id, used as the suffix in the
		 * `woodev_pickup_config_{suffix}` JS config global name and — through
		 * {@see self::nonce_node_id()} — in the nonce node's DOM id and its checkout-fragment
		 * key.
		 *
		 * COLLAPSING IS THE BUG THIS GUARDS (issue #142). Replacing every character outside
		 * `[a-z0-9_]` with `_` is not injective: `carrier-a`, `carrier.a` and `carrier_a` all
		 * produce `carrier_a`. Two shipping plugins with ids that near on one checkout page
		 * then share a config global (the second `wp_localize_script()` wins outright), a
		 * nonce node, and a fragment key — so one plugin's picker reads the other's REST
		 * nonce and pickup field id. Nothing about that failure looks like an id collision
		 * from the browser, which is what makes it worth spending a few characters to
		 * prevent.
		 *
		 * An id that already IS a valid identifier is returned untouched, so the common case
		 * keeps a readable global name; only a REWRITTEN id pays for a short digest of the
		 * ORIGINAL, which is what makes two different originals land on two different
		 * suffixes. Collision-resistant rather than provably injective: a raw id could in
		 * principle be spelled to match another id's digest, but that is a 32-bit coincidence
		 * an author would have to construct deliberately, not something two carrier plugins
		 * stumble into.
		 *
		 * The suffix is never read by the browser as a literal — `pickup-mount.js` discovers
		 * configs by scanning `window` for the `woodev_pickup_config_` PREFIX, and takes the
		 * nonce node's id from the config's own `nonceNodeId` — so its exact spelling is a
		 * framework-internal detail, not a contract. Mirrored, deliberately, in
		 * {@see \Woodev\Framework\Shipping\Checkout\Checkout_Handler::config_object_suffix()};
		 * change one and look at the other.
		 *
		 * @since 2.0.2
		 *
		 * @return string
		 */
		private function config_object_suffix(): string {
			$sanitized = (string) preg_replace( '/[^a-z0-9_]/i', '_', $this->plugin_id );

			return $sanitized === $this->plugin_id
				? $sanitized
				: $sanitized . '_' . substr( md5( $this->plugin_id ), 0, 8 );
		}

		/**
		 * Resolves the filesystem path to a shipping-framework asset.
		 *
		 * Mirrors
		 * {@see \Woodev\Framework\Shipping\Checkout\Checkout_Handler}'s own asset-path
		 * helper. This file lives in `pickup/`, a direct child of the shipping-method root;
		 * `assets/` is ALSO a direct child of that root — a sibling of `pickup/`, not of
		 * this file's own directory.
		 *
		 * Callers pass the SOURCE name (`js/frontend/pickup-geo.js`); the `.min` sibling is what is
		 * resolved unless `SCRIPT_DEBUG` is on ({@see \Woodev_Plugin::get_assets_suffix()}). A name that
		 * is already minified (a vendored file) is returned as given.
		 *
		 * @since 2.0.2
		 *
		 * @param string $relative path relative to the assets directory.
		 *
		 * @return string absolute filesystem path to the asset.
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
		 * @since 2.0.2
		 *
		 * @param string $relative path relative to the assets directory.
		 *
		 * @return string absolute URL to the asset.
		 */
		private static function asset_url( string $relative ): string {
			$file = self::asset_path( $relative );

			return plugins_url( basename( $file ), $file );
		}

		/**
		 * Reports whether an asset file exists on disk.
		 *
		 * `protected static`, not `private`, purely so a test subclass can force it `true`
		 * to exercise {@see self::enqueue_script_if_built()}/{@see self::enqueue_style_if_built()}'s
		 * "built" branch without writing a real file into the assets directory. The real
		 * (default) implementation is a plain `file_exists()` — each SP-5 asset reports
		 * `true`/`false` independently as its own task lands (`pickup-datasource.js` as of
		 * Task 11; `pickup-mount.js`, the map-provider script, and the stylesheet as of
		 * Tasks 12–15). The modal shell (`woodev-modal.js`) is no longer one of these checks —
		 * it moved to a framework-side registration (see {@see self::enqueue_assets()}'s own
		 * docblock) that this class does not gate. This is exactly the "skip a not-yet-built
		 * asset" behaviour {@see self::enqueue_assets()} exists to get right for what remains.
		 *
		 * @since 2.0.2
		 *
		 * @param string $path absolute filesystem path to the asset.
		 *
		 * @return bool
		 */
		protected static function asset_exists( string $path ): bool {
			return file_exists( $path );
		}

		/**
		 * Resolves an asset's cache-busting version string.
		 *
		 * Uses the file's own mtime (so a later task's file gets a fresh version the
		 * moment it lands), falling back to {@see \Woodev_Plugin::VERSION} only as a
		 * defensive fallback for a file removed between
		 * {@see self::asset_exists()}'s check and this call — every real call site checks
		 * `asset_exists()` first, so the fallback branch is not expected to be reached in
		 * practice.
		 *
		 * @since 2.0.2
		 *
		 * @param string $path absolute filesystem path to the asset.
		 *
		 * @return string
		 */
		private static function asset_version( string $path ): string {
			return file_exists( $path ) ? (string) filemtime( $path ) : (string) \Woodev_Plugin::VERSION;
		}
	}

endif;
