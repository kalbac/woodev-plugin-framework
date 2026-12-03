<?php
/**
 * Woodev Location Service
 *
 * The single entry point every other framework layer (REST, checkout config,
 * pickup) uses to talk to the Location Provider layer (Task 6; spec §4.1, D2,
 * D9, D15). Composes the pieces Tasks 1-5 already built — the provider
 * registry, the dual customer-location store, and the lazy adapter
 * resolution cache — into one façade; it owns no storage and no provider
 * logic of its own, and never reimplements any of theirs.
 *
 * @since 2.0.2
 */

namespace Woodev\Framework\Shipping\Location;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
} // Exit if accessed directly

if ( ! class_exists( '\\Woodev\\Framework\\Shipping\\Location\\Location_Service' ) ) :

	/**
	 * Façade over the Location Provider layer's PHP-side subsystems.
	 *
	 * @since 2.0.2
	 */
	class Location_Service {

		/**
		 * Filter tag: lets a plugin override the D15 chain's resolved provider
		 * for one level (chosen → bundled fallback → null — see
		 * {@see self::provider_for_level()}). Receives (and must return) a
		 * {@see Location_Provider} or `null`. Left in place even though
		 * nothing in this codebase consumes it yet (project preference:
		 * extension hooks are not gated on having a consumer) — this is the
		 * one genuinely NEW decision surface this task introduces (the
		 * per-level chain resolution), which is why this façade adds exactly
		 * this one hook and no others.
		 *
		 * @since 2.0.2
		 * @var string
		 */
		public const FILTER_PROVIDER_FOR_LEVEL = 'woodev_location_provider_for_level';

		/**
		 * Filters the FINAL resolved country for the checkout-field -> WooCommerce-store-setting
		 * -> `RU` fallback chain (issue #296) — see {@see self::resolve_default_country()} for the
		 * full chain and why this filter runs on every resolution, not only when the store's own
		 * base location is unusable (PR #320 review, finding 2). Left in place even though nothing
		 * in this codebase consumes it yet (project preference: extension hooks are not gated on
		 * having a consumer).
		 *
		 * @since 2.0.2
		 * @var string
		 */
		public const FILTER_DEFAULT_COUNTRY = 'woodev_location_default_country';

		/**
		 * Filter tag: the store-wide closed settlement choice of city mode (range-shipping city mode
		 * spec §2, §4.2). Receives and must return
		 * `array{ records: Location_Record[], hide_field: bool }`; `records` empty means «off».
		 *
		 * A list of the places the checkout's settlement field offers — presentation granularity,
		 * never a delivery boundary (K10). Read once per request ({@see self::get_settlement_choices()});
		 * hook it no later than `init`. Its only source is the range plugin's «Доставка в городе».
		 *
		 * @since 2.0.26
		 * @var string
		 */
		public const FILTER_SETTLEMENT_CHOICES = 'woodev_location_settlement_choices';

		/**
		 * Filter tag: a fixed default locality that overrides the store's own «Локация» policy for
		 * this request, without writing it (city mode spec §2, §4.2). Receives `null` and the
		 * customer's country code (ISO-3166 alpha-2, upper-case) and returns a
		 * {@see Location_Record} or `null`; a record makes the policy `fixed` with that record.
		 *
		 * City mode hooks it with the single listed place of that country, so that place is
		 * prefilled exactly like a merchant's fixed default; a country with several or no places
		 * gets `null` and the store's own policy. A consumer registers with `accepted_args = 2`,
		 * or WordPress delivers only the first argument.
		 *
		 * @since 2.0.26
		 * @since 2.0.26 Passes the customer's country as the second argument.
		 * @var string
		 */
		public const FILTER_DEFAULT_LOCALITY = 'woodev_location_default_locality';

		/**
		 * Filter tag: overrides {@see self::cached_region_lookup()}'s cache TTL
		 * (issue #551) — see that method's own docblock for the full
		 * reasoning and default.
		 *
		 * @since 2.0.2
		 * @var string
		 */
		public const FILTER_REGION_ANCESTOR_CACHE_TTL = 'woodev_location_region_ancestor_cache_ttl';

		/**
		 * Filter tag: the result of this reconciliation step for a geoip-located
		 * record whose own country disagrees with {@see self::customer_shipping_country()}
		 * (#587) — see {@see self::resolve_geoip_default()} for the refusal this filter
		 * runs on top of. This is NOT necessarily the final answer served to the
		 * customer: a value that overrides the refusal here can still be refused
		 * later by {@see self::get_customer_record()}'s staleness gate. Receives the
		 * refusal (`null`) plus the refused record and the country it was compared
		 * against, purely as a diagnostic/override seam — nothing in this codebase
		 * consumes it yet (project preference: extension hooks are not gated on
		 * having a consumer).
		 *
		 * The return is validated: only a {@see Location_Record} instance or `null`
		 * is accepted from a hooked callback. Anything else degrades to `null` — the
		 * refusal stands, silently and safely.
		 *
		 * @since 2.0.2
		 * @var string
		 */
		public const FILTER_GEOIP_COUNTRY_MISMATCH = 'woodev_location_geoip_country_mismatch';

		/**
		 * Transient key prefix {@see self::cached_region_lookup()} stores under
		 * — `self::class`-owned, mirrors the naming
		 * {@see \Woodev_Test_Cdek_Location_Provider}'s own `REGIONS_TRANSIENT_PREFIX`
		 * uses for the same kind of provider-dictionary fact.
		 *
		 * @since 2.0.2
		 * @var string
		 */
		private const REGION_ANCESTOR_CACHE_PREFIX = 'woodev_location_region_ancestor_';


		/**
		 * Transient key prefix {@see self::cached_region_dictionary()} stores
		 * under (issue #551 round 2) — a whole provider+country REGION
		 * dictionary, keyed separately from {@see self::REGION_ANCESTOR_CACHE_PREFIX}'s
		 * single-key answers because the two are fetched through different
		 * provider calls ({@see Location_Provider::list_localities()} vs.
		 * {@see Location_Provider::resolve_key()}) and must not collide.
		 *
		 * @since 2.0.2
		 * @var string
		 */
		private const REGION_DICTIONARY_CACHE_PREFIX = 'woodev_location_region_dictionary_';

		/**
		 * @since 2.0.2
		 * @var Location_Provider_Registry
		 */
		private Location_Provider_Registry $registry;

		/**
		 * @since 2.0.2
		 * @var Customer_Location_Store
		 */
		private Customer_Location_Store $customer_store;

		/**
		 * @since 2.0.2
		 * @var Location_Resolution_Cache
		 */
		private Location_Resolution_Cache $resolution_cache;

		/**
		 * Memoizes a resolved-but-NOT-persisted default for the rest of THIS
		 * request (review finding F1): a guest REST request has no session yet
		 * until {@see \Woodev\Framework\Shipping\Rest_Api\Location_Controller}'s
		 * own session bridge runs (WooCommerce does not initialize `WC()->session`
		 * for a plain custom REST route — gotcha `guest-session-write-needs-the-
		 * cart-cookie`), so {@see Customer_Location_Store::set()} can legitimately
		 * return `false` right after {@see self::resolve_default()} succeeded.
		 * Without this, {@see self::get_customer_record()} would (a) lose the
		 * answer it just computed by re-reading a store that never persisted it,
		 * AND (b) re-run {@see self::resolve_default()} — a fresh provider call,
		 * for `geoip` — on every subsequent call within the SAME request.
		 *
		 * Deliberately NOT set when {@see self::resolve_default()} itself
		 * returns `null` (a genuine "no answer" miss, e.g. an unresolvable
		 * geo-IP, or a `fixed` re-resolution that found nothing) — there is
		 * no record to serve. That miss is memoized for the request by
		 * {@see self::$default_resolved} instead (#1025).
		 *
		 * @since 2.0.2
		 * @var Location_Record|null
		 */
		private ?Location_Record $unpersisted_default = null;

		/**
		 * The request's answer of {@see self::FILTER_SETTLEMENT_CHOICES}, or `null` before the
		 * first read. Static, not per instance: every plugin's facade must see the same list.
		 *
		 * @since 2.0.26
		 * @var array{records: Location_Record[], hide_field: bool}|null
		 */
		private static ?array $settlement_choices = null;

		/**
		 * How many {@see self::without_settlement_choices()} calls are in progress.
		 *
		 * @since 2.0.26
		 * @var int
		 */
		private static int $settlement_choices_suspended = 0;

		/**
		 * How many {@see self::in_checkout_view()} calls are in progress.
		 *
		 * @since 2.0.26
		 * @var int
		 */
		private static int $checkout_view_depth = 0;

		/**
		 * Whether {@see self::resolve_default()} already ran in THIS request (#1025).
		 *
		 * The RESOLUTION is memoized — a record, or `null` for a miss or a failure — not the
		 * staleness gate that follows it: one classic-checkout render reads the customer record
		 * from the checkout config, the pickup handler and the provider-selection scope, and a
		 * hung provider would otherwise be waited on (8 s each) at every one of those reads.
		 * Once per request PER INSTANCE (#1036): the memo is a field of this object, so readers
		 * holding different instances each wait. The framework therefore wires the plugin's
		 * single {@see \Woodev\Framework\Shipping\Shipping_Plugin::get_location_service()}
		 * instance into the checkout handler and the pickup handler's selection scope (the pickup
		 * handler itself already reads it); only an explicitly injected instance stays separate. Per
		 * request only for ordinary default resolution (for example, geo-IP). A stranded
		 * fixed default separately caches its re-resolution outcome in a five-minute
		 * transient (#1624), so provider failures recover promptly without retrying on every
		 * page view. Cleared wherever the customer's record is written or forgotten
		 * ({@see self::forget_default_resolution()}).
		 *
		 * @since 2.0.2
		 * @var bool
		 */
		private bool $default_resolved = false;

		/**
		 * User meta holding the signature of the saved city that last resolved to no unambiguous
		 * record (#1075) — the persisted negative cache.
		 *
		 * @since 2.0.2
		 * @var string
		 */
		private const SAVED_CITY_MISS_META = '_woodev_location_saved_city_miss';

		/**
		 * How many saved-city miss signatures are kept per customer (#1075).
		 */
		private const SAVED_CITY_MISS_LIMIT = 10;

		/**
		 * Words that name an administrative TYPE rather than the region itself — the same list,
		 * for the same purpose, as `TYPE_WORDS` in `src/checkout-blocks/mapping.ts`
		 * ({@see self::record_state_code()}).
		 *
		 * @since 2.0.2
		 * @var array<int, string>
		 */
		private const REGION_TYPE_WORDS = [ 'область', 'обл', 'край', 'республика', 'респ', 'автономный', 'автономная', 'округ', 'ао', 'федеральный', 'город', 'городской', 'г', 'region', 'oblast', 'republic', 'province', 'state', 'county', 'city', 'of' ];

		/**
		 * Signature of the saved city already looked up in THIS request (#1075), so a miss costs
		 * one provider call at most and a hit is not re-asked while the write settles.
		 *
		 * @since 2.0.2
		 * @var string|null
		 */
		private ?string $saved_city_attempted = null;

		/**
		 * The memoized answer of {@see self::resolve_default()} — meaningful only while
		 * {@see self::$default_resolved} is `true` (#1025).
		 *
		 * @since 2.0.2
		 * @var Location_Record|null
		 */
		private ?Location_Record $resolved_default = null;

		/**
		 * Whether {@see self::with_explicit_record()} is running, i.e. whether the customer
		 * accessors answer {@see self::$explicit_record} instead of the customer store (#965).
		 *
		 * A separate flag rather than `null !== $explicit_record`: an admin request with no
		 * destination record must answer «no record», never fall through to the ADMIN's own store.
		 *
		 * @since 2.0.2
		 * @var bool
		 */
		private bool $has_explicit_record = false;

		/**
		 * The destination record {@see self::with_explicit_record()} put in force, or `null`
		 * for «this call has no record».
		 *
		 * @since 2.0.2
		 * @var Location_Record|null
		 */
		private ?Location_Record $explicit_record = null;

		/**
		 * Constructor.
		 *
		 * Every collaborator is optional and defaults to the production
		 * instance a caller would otherwise build by hand:
		 * {@see Location_Provider_Registry::instance()} (the shared
		 * fleet-wide singleton Task 3 already owns — this façade does NOT
		 * build its own registry) and fresh {@see Customer_Location_Store} /
		 * {@see Location_Resolution_Cache} instances (both already expose
		 * their own `protected function session()` test seam; this façade
		 * neither wraps nor duplicates it, it simply hands the real
		 * collaborator to a caller — or a test's probe subclass — as-is).
		 * Tests inject fakes/probes for the latter two exactly as
		 * `CustomerLocationStoreTest` and `LocationResolutionCacheTest`
		 * already do, with the real registry singleton reset via
		 * {@see Location_Provider_Registry::reset_for_tests()}.
		 *
		 * @since 2.0.2
		 *
		 * @param Location_Provider_Registry|null $registry         Provider registry; defaults to the shared singleton.
		 * @param Customer_Location_Store|null    $customer_store   Customer location store; defaults to a fresh instance.
		 * @param Location_Resolution_Cache|null  $resolution_cache Adapter resolution cache; defaults to a fresh instance.
		 */
		public function __construct(
			?Location_Provider_Registry $registry = null,
			?Customer_Location_Store $customer_store = null,
			?Location_Resolution_Cache $resolution_cache = null
		) {
			$this->registry         = $registry ?? Location_Provider_Registry::instance();
			$this->customer_store   = $customer_store ?? new Customer_Location_Store();
			$this->resolution_cache = $resolution_cache ?? new Location_Resolution_Cache();
		}

		/**
		 * Whether the layer is fully usable right now: the activation gate is
		 * open (Task 3), an active provider resolves, AND that provider
		 * reports itself configured ({@see Location_Provider::is_configured()},
		 * Task 6/7 contract).
		 *
		 * This is the STRONGER question {@see Location_Provider_Registry::is_needed()}'s
		 * own docblock explicitly defers to this method: the registry only
		 * answers "did a plugin declare need", not "is there actually a
		 * working provider behind that declaration" — e.g. the gate is open,
		 * a provider is active, but it has no API token configured yet.
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		public function is_active(): bool {
			if ( ! $this->registry->is_needed() ) {
				return false;
			}

			$provider = $this->registry->get_active_provider();

			return null !== $provider && $provider->is_configured();
		}

		/**
		 * Gets the customer's current location record, WITH the `implicit`
		 * flag and the write timestamp — the full shape
		 * {@see Customer_Location_Store::get()} already returns, passed
		 * through unchanged rather than narrowed to a bare record: a caller
		 * needs the flag too (e.g. to decide whether to still show a "please
		 * choose your locality" prompt, spec §4.6 — an implicit default must
		 * never look like a real customer answer).
		 *
		 * This is the LAZY TRIGGER for the store-level default-locality policy
		 * (Task 14; spec D11, §4.6): when the customer has NO record at all
		 * yet, {@see self::resolve_default()} is consulted and, when it
		 * answers a record, written back through {@see Customer_Location_Store::set()}
		 * flagged `implicit` — so every caller of this method (cart shipping
		 * calculation, checkout render) gets the default with zero extra
		 * wiring, and a policy that resolves nothing (`off`, or a `geoip`/
		 * `fixed` miss) costs nothing beyond the one resolution attempt. Once
		 * a record exists — real or implicit — this method never resolves a
		 * default again for it: the early return above short-circuits before
		 * {@see self::resolve_default()} is ever reached, which is also what
		 * keeps this NOT running on every request (a second call within the
		 * same request, or a later request once the write above landed, finds
		 * `$current` non-null and returns immediately).
		 *
		 * A STORED record no longer counts as "having one" once
		 * {@see self::gated_current_entry()} drops it as STALE (#346/#333) —
		 * see that method and {@see self::is_customer_record_stale()} for the
		 * two staleness rules. A stale-only store therefore behaves EXACTLY
		 * like an empty one: the lazy default trigger below runs for it too,
		 * on every read, since nothing is ever written back for a stale
		 * record (the blob itself is left on disk — see
		 * {@see self::gate_chain()}'s own docblock).
		 *
		 * A FRESHLY-RESOLVED default is gated too, BEFORE it is ever served or
		 * persisted (adversarial review finding, s78 — FIX 1): every return
		 * point of this method, including the default-resolution branches
		 * below, now answers a GATED view or `null`, never a raw one, so this
		 * accessor can never disagree with {@see self::get_customer_chain()}
		 * about whether the customer has a location. Before this fix,
		 * `resolve_default()` resolved against the store-setting/`RU` floor
		 * ({@see self::resolve_default_country()}) while the gate's rule (b)
		 * compares against the LIVE {@see self::customer_shipping_country()};
		 * a customer who dropped an old `RU` record after switching to `BY`
		 * would resolve a fresh `RU` default, the re-read gate would reject
		 * it as stale, and the ungated fallback served it anyway — a record
		 * `get_customer_record()` handed out while `get_customer_chain()`
		 * answered `null` for the exact same state. The chosen fix is to gate
		 * the default rather than to make `resolve_default()` country-aware:
		 * a `fixed` default is a merchant-picked, specific locality whose
		 * country cannot be bent to match an arbitrary customer without
		 * picking a DIFFERENT locality (defeating what `fixed` means), and a
		 * `geoip` default's country comes from the IP, not from the checkout
		 * field — neither can honestly be re-targeted at the gate's country
		 * authority. Gating is also simpler: it reuses the exact rule already
		 * trusted for stored records instead of inventing a second country
		 * chain for resolution alone. When a resolved default cannot pass
		 * its own gate, this method answers `null` — precisely what
		 * {@see self::get_customer_chain()} answers for the same state, per
		 * this method's contract: "customer has no location" — rather than
		 * silently degrading into a location the gate itself would refuse
		 * to serve back.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Added the lazy default-locality resolution trigger
		 *              (Task 14; spec D11).
		 * @since 2.0.2 Memoizes a resolved-but-unpersisted default for the rest
		 *              of the request, and serves it directly rather than
		 *              re-reading a store that failed to write it (review
		 *              finding F1 — {@see self::$unpersisted_default}).
		 * @since 2.0.2 Routes the stored chain through {@see self::gated_current_entry()}
		 *              rather than reading {@see Customer_Location_Store::get()}
		 *              directly, so a STALE record (#346/#333) is treated as
		 *              absent and the lazy default trigger runs for it exactly
		 *              as it does for an empty store.
		 * @since 2.0.2 Gates a freshly-resolved (or cached-unpersisted) default
		 *              against the SAME staleness rule a stored record must
		 *              pass, answering `null` rather than an ungated record
		 *              when it fails (adversarial review finding, s78 — see
		 *              above).
		 * @since 2.0.2 Added the optional `$for_country` parameter, threaded
		 *              through to the gate (#350/#352 follow-up).
		 *
		 * @param string|null $for_country Optional ISO-3166 alpha-2 country code — see {@see self::is_customer_record_stale()}.
		 *
		 * @return array{record: Location_Record, implicit: bool, saved_at: int}|null
		 */
		public function get_customer_record( ?string $for_country = null ): ?array {
			if ( $this->has_explicit_record ) {
				return $this->explicit_entry();
			}

			$current = $this->gated_current_entry( $for_country );

			if ( null !== $current ) {
				return $current;
			}

			// #1075: the store's default never overrides a city WooCommerce already holds
			// for the customer (profile meta or the session's customer) — the saved text
			// stays in the field. Checked BEFORE the memoized unpersisted default is
			// served, and never memoized itself: the customer can gain a city later in the request.
			$saved_city = $this->saved_city_for_checkout();

			if ( '' !== $saved_city ) {
				// #1075 round 2: the saved city is resolved into a record ONCE (logged-in
				// customers only) so the cascade has a settlement to scope the address by.
				return $this->resolve_saved_city_entry( $saved_city, $for_country );
			}

			if ( null !== $this->unpersisted_default ) {
				return $this->is_customer_record_stale( $this->unpersisted_default, $for_country )
					? null
					: self::implicit_entry( $this->unpersisted_default );
			}

			// A customer's own record is read here, so the lazy default-locality lookup — geoip
			// `locate()` or the stranded-default re-resolution `suggest()` — is a call the visitor
			// waits for while the page renders or the order is processed: the checkout budget
			// (#1025). An admin destination normally comes in as the explicit record, which returned
			// above; the one exception is the admin default-locality picker's suggest with a
			// non-empty scope, which reaches get_customer_chain() with no explicit record and so
			// gets the same 8 s lazy default — benign, its behaviour is unchanged. A timeout is
			// already answered as «no default» by both paths, and the answer (even `null`) is
			// memoized for the request (per instance — the framework shares the plugin's one
			// instance among its readers, #1036) so a hung provider is waited on once, not once
			// per read.
			if ( ! $this->default_resolved ) {
				$this->resolved_default = \Woodev_API_Request_Purpose::run_at_checkout( fn() => $this->resolve_default() );
				$this->default_resolved = true;
			}

			$default = $this->resolved_default;

			if ( null === $default ) {
				return null;
			}

			if ( $this->is_customer_record_stale( $default, $for_country ) ) {
				// The resolved default cannot pass the SAME gate a stored
				// record would have to pass (#346/#333) — see this method's
				// own docblock (FIX 1) for why serving it anyway would
				// disagree with get_customer_chain(). Neither persisted nor
				// served: a later call in the same request re-gates the
				// memoized resolution (#1025) without asking the provider
				// again.
				return null;
			}

			if ( $this->customer_store->set( $default, true ) ) {
				// Re-read through the SAME gate: a default that just passed
				// the pre-check above is expected to survive it (nothing
				// about persisting it changes its provider or country), but
				// re-gating here rather than trusting that keeps this
				// accessor's contract uniform — every return point answers a
				// gated view, never a raw one. Falls back to the in-memory
				// entry on the theoretical chance it does not (this is now
				// truly theoretical: the pre-check above already validated
				// it against the same rule).
				return $this->gated_current_entry( $for_country ) ?? self::implicit_entry( $default );
			}

			// The write failed (no session yet on this guest REST request — see
			// self::$unpersisted_default). The resolution itself still
			// succeeded and already passed the gate above: serve it for THIS
			// call, and remember it so a later call in the SAME request
			// neither loses it nor re-triggers resolve_default() a second
			// time.
			$this->unpersisted_default = $default;

			return self::implicit_entry( $default );
		}

		/**
		 * Runs `$callback` with the customer accessors answering an EXPLICIT record instead of the
		 * customer store (#965, spec `2026-09-27-710-create-edit-order-design.md` D2 «Mine 3»).
		 *
		 * The admin rate calculator prices a package for a destination the manager typed in — not
		 * for anybody's session. Carrier rate code reads its destination through
		 * {@see self::get_customer_record()}, {@see self::get_customer_chain()},
		 * {@see self::get_customer_record_at()} or `resolve_for( $plugin )` with no record, and
		 * every one of those would otherwise read the ADMIN's own stored location (or lazily seed a
		 * default into it). For the duration of the call they all answer `$record` — a non-implicit,
		 * ungated entry — and the store is neither read nor written. `null` means «no destination
		 * record»: the accessors then answer `null` rather than falling back to the store.
		 *
		 * Scoped to this call: the previous state is restored in a `finally`, so a throwing
		 * callback cannot leave the override in force, and nested calls unwind correctly.
		 *
		 * @since 2.0.2
		 *
		 * @param Location_Record|null $record   The destination record, or `null` for none.
		 * @param callable             $callback Called with no arguments.
		 *
		 * @return mixed Whatever `$callback` returns.
		 */
		public function with_explicit_record( ?Location_Record $record, callable $callback ) {
			$previous_has_record = $this->has_explicit_record;
			$previous_record     = $this->explicit_record;

			$this->has_explicit_record = true;
			$this->explicit_record     = $record;

			try {
				return $callback();
			} finally {
				$this->has_explicit_record = $previous_has_record;
				$this->explicit_record     = $previous_record;
			}
		}

		/**
		 * The {@see self::get_customer_record()} entry for the explicit record in force, or `null`.
		 *
		 * @since 2.0.2
		 *
		 * @return array{record: Location_Record, implicit: bool, saved_at: int}|null
		 */
		private function explicit_entry(): ?array {
			if ( null === $this->explicit_record ) {
				return null;
			}

			return [
				'record'   => $this->explicit_record,
				'implicit' => false,
				'saved_at' => time(),
			];
		}

		/**
		 * Builds the {@see self::get_customer_record()} response shape for a
		 * resolved default that {@see Customer_Location_Store::set()} could not
		 * (yet) persist — see {@see self::$unpersisted_default}.
		 *
		 * @since 2.0.2
		 *
		 * @param Location_Record $record The resolved default.
		 *
		 * @return array{record: Location_Record, implicit: bool, saved_at: int}
		 */
		private static function implicit_entry( Location_Record $record ): array {
			return [
				'record'   => $record,
				'implicit' => true,
				'saved_at' => time(),
			];
		}

		/**
		 * Gets the customer's whole location CHAIN (location-chain design §3:
		 * `docs-internal/specs/2026-08-15-location-chain-design.md`) — every
		 * level the customer has picked that {@see Customer_Location_Store::set()}
		 * has not since dropped AND that still passes the staleness gate
		 * (#346/#333, {@see self::gate_chain()}), plus which level is
		 * `current`.
		 *
		 * Routed through {@see self::get_customer_record()} FIRST, same as
		 * {@see self::get_customer_record_at()} — never
		 * {@see Customer_Location_Store::get_chain()} directly — so the lazy
		 * default-locality trigger (spec D11, §4.6) stays in that ONE place: a
		 * caller reaching for the chain before any record exists yet (or
		 * before anything SURVIVING one exists — a fully-stale chain reads
		 * exactly like an empty one) still gets the store seeded exactly as a
		 * caller reaching for {@see self::get_customer_record()} would.
		 *
		 * The chain itself is then re-read and gated a second time (rather
		 * than reused from that first call) — not free, but not I/O either:
		 * {@see self::gate_chain()} performs no I/O of its own, but a normal
		 * `/suggest` call with a full 3-level chain still costs roughly seven
		 * ownership walks ({@see self::provider_for_level()}, once per
		 * surviving record in EACH of the two gate passes) plus provider and
		 * customer-country resolution before any actual provider work runs —
		 * cheap relative to a network call, not free. Re-gating here (rather
		 * than reusing `get_customer_record()`'s bare entry) keeps this method
		 * correct even though it cannot simply reuse that entry: THIS method
		 * needs every surviving record, not only the one at `current`.
		 *
		 * Also covers the {@see self::$unpersisted_default} gap (review finding
		 * F1): when {@see self::get_customer_record()} just resolved a default
		 * that {@see Customer_Location_Store::set()} could not (yet) persist — a
		 * guest REST request whose session bridge has not run yet — the STORE's
		 * own {@see Customer_Location_Store::get_chain()} legitimately still
		 * answers `null` (nothing landed there), even though
		 * {@see self::get_customer_record()} just answered a record. Without
		 * this, a caller of THIS method would see nothing for the exact same
		 * customer a sibling call to {@see self::get_customer_record()} just
		 * served an answer to — two accessors of the same in-request state
		 * disagreeing. Handled by building a synthetic one-entry chain (the
		 * resolved default at its own level) directly from what
		 * {@see self::get_customer_record()} already returned, rather than
		 * re-deriving it.
		 *
		 * BOTH return shapes are passed through {@see self::with_derived_region_ancestor()}
		 * (issue #551) before this method ever answers — a settlement-only
		 * chain (persisted OR this synthetic one) scopes nothing for its own
		 * search until a region entry exists alongside it, and the store-level
		 * default-locality policy only ever seeds the SETTLEMENT it was
		 * configured with, never a region. Applying the same enrichment to
		 * both shapes is deliberate, not incidental: they must never disagree
		 * about whether a region is derivable for the same underlying record.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Gates the stored chain against staleness (#346/#333,
		 *              {@see self::gate_chain()}) rather than returning
		 *              {@see Customer_Location_Store::get_chain()}'s raw
		 *              answer.
		 * @since 2.0.2 Added the optional `$for_country` parameter, threaded
		 *              through to {@see self::get_customer_record()} and
		 *              {@see self::gate_chain()} (#350/#352 follow-up).
		 * @since 2.0.2 Fills a missing REGION ancestor from the settlement
		 *              record's own published ancestors, on both return shapes
		 *              (issue #551), via {@see self::with_derived_region_ancestor()}.
		 *
		 * @param string|null $for_country Optional ISO-3166 alpha-2 country code — see {@see self::is_customer_record_stale()}.
		 *
		 * @return array{records: array<string, Location_Record>, current: string, implicit: bool, saved_at: int}|null
		 */
		public function get_customer_chain( ?string $for_country = null ): ?array {
			$current = $this->get_customer_record( $for_country );

			if ( null === $current ) {
				return null;
			}

			if ( $this->has_explicit_record ) {
				// #965: a one-entry chain built from the explicit record, never the store's.
				return $this->with_derived_region_ancestor(
					[
						'records'  => [ $current['record']->level() => $current['record'] ],
						'current'  => $current['record']->level(),
						'implicit' => false,
						'saved_at' => $current['saved_at'],
					]
				);
			}

			$raw   = $this->customer_store->get_chain();
			$gated = null === $raw ? null : $this->gate_chain( $raw, $for_country );

			if ( null !== $gated ) {
				return $this->with_derived_region_ancestor( $gated );
			}

			// self::$unpersisted_default (review finding F1, see docblock above):
			// the store has nothing persisted yet, but get_customer_record() just
			// resolved (and could not write) a default. Build the one-entry chain
			// that write WOULD have produced, so this accessor agrees with it.
			return $this->with_derived_region_ancestor(
				[
					'records'  => [ $current['record']->level() => $current['record'] ],
					'current'  => $current['record']->level(),
					'implicit' => $current['implicit'],
					'saved_at' => $current['saved_at'],
				]
			);
		}

		/**
		 * Fills a chain's missing REGION ancestor from its SETTLEMENT record's
		 * own published `ancestors()` (issue #551 — the sibling gap #538 left
		 * open: that fix narrows the POPULAR list via ancestor INTERSECTION,
		 * answerable from the flat set alone, but scoping a provider `/suggest`
		 * call needs one specific region KEY, which the flat set — deliberately,
		 * see {@see Location_Record::parse_ancestors()}'s own docblock — cannot
		 * name by itself; only asking the record's own provider, via
		 * {@see self::region_ancestor_of()}, can answer which ancestor IS the
		 * region).
		 *
		 * NEVER overrides an already-present `records['region']` — a customer's
		 * own region pick always wins, and this can never disturb it. A no-op
		 * whenever there is no settlement to derive from either.
		 *
		 * Additive only: `current` is left exactly as given — a derived region
		 * is shallower than the settlement it came from, so it can never BE
		 * `current` — and every other key on `$chain` passes through unchanged.
		 *
		 * @since 2.0.2
		 *
		 * @param array{records: array<string, Location_Record>, current: string, implicit: bool, saved_at: int} $chain
		 *
		 * @return array{records: array<string, Location_Record>, current: string, implicit: bool, saved_at: int}
		 */
		private function with_derived_region_ancestor( array $chain ): array {
			if ( isset( $chain['records'][ Location_Record::LEVEL_REGION ] ) || ! isset( $chain['records'][ Location_Record::LEVEL_SETTLEMENT ] ) ) {
				return $chain;
			}

			$settlement = $chain['records'][ Location_Record::LEVEL_SETTLEMENT ];

			// The customer's own chain is read while the visitor waits (a page render, an order being
			// processed): the checkout budget (#1025). The explicit record is the ADMIN's typed-in
			// destination — it keeps the budget its caller already set. A timeout is answered as «no
			// region» by both derivation paths.
			$region = $this->has_explicit_record
				? $this->region_ancestor_of( $settlement )
				: \Woodev_API_Request_Purpose::run_at_checkout( fn() => $this->region_ancestor_of( $settlement ) );

			if ( null !== $region ) {
				$chain['records'][ Location_Record::LEVEL_REGION ] = $region;
			}

			return $chain;
		}

		/**
		 * Derives `$settlement`'s REGION-level ancestor, if its own provider can
		 * identify one (issue #551).
		 *
		 * Asks the SAME provider that produced `$settlement` — never
		 * {@see self::provider_for_level()}, which could resolve to a DIFFERENT
		 * provider in a mixed D15 chain — because an ancestor key is namespaced
		 * to whichever provider published it
		 * ({@see Location_Record::parse_ancestors()}'s own enforcement), so only
		 * that exact provider can ever resolve it back.
		 *
		 * **Two derivation paths, LIST preferred (issue #551 round 2).** A live
		 * rig measurement against the test CDEK contour caught round 1's
		 * `CAPABILITY_RESOLVE_KEY`-only approach returning a WRONG region (a
		 * `resolve_key()` bug in that fixture, tracked and fixed separately as
		 * #553, made this observable — but the framework-level fragility of
		 * resting the whole feature on ONE optional, per-key provider call is
		 * real regardless of that specific bug):
		 *
		 * 1. {@see Location_Provider::CAPABILITY_LIST} — preferred when the
		 *    provider declares it. One cached call
		 *    ({@see self::cached_region_dictionary()}) fetches the provider's
		 *    WHOLE region dictionary for the settlement's country — the same
		 *    source `related-list:region` already trusts
		 *    ({@see Location_Provider_Registry::inject_related_list_states()})
		 *    — and every
		 *    ancestor is checked against it locally, in memory, with no further
		 *    provider round-trips.
		 * 2. {@see Location_Provider::CAPABILITY_RESOLVE_KEY} — fallback for a
		 *    provider that cannot enumerate at all (DaData: query-driven API
		 *    only, never declares `CAPABILITY_LIST`), via
		 *    {@see self::cached_region_lookup()}, one resolve per ancestor key.
		 *
		 * Tries each published ancestor in turn — {@see Location_Record::parse_ancestors()}'s
		 * flat SET can carry more than one (e.g. a district alongside a region).
		 *
		 * **The guard (#553).** Whichever path answers, the candidate is
		 * accepted ONLY when its own `key()` is actually one of `$settlement`'s
		 * published `ancestors()` — never on the strength of "a provider call
		 * returned a region-level record". This is what makes the derivation
		 * safe against a provider-side bug that answers a WRONG region for the
		 * key it was asked about (exactly what the unfixed #553 fixture did):
		 * a region the settlement does not actually descend from can never be
		 * accepted, regardless of which derivation path or which provider
		 * produced it.
		 *
		 * `null` when the provider is not registered, declares neither
		 * capability, `$settlement` publishes no ancestors, or no candidate
		 * survives the guard above — every provider-side outcome (an unknown
		 * key, a non-region level, an actual failure, or a wrong-but-region-
		 * shaped answer) degrades to "no region" here; see
		 * {@see self::cached_region_lookup()} for why an outright failure
		 * specifically is never cached.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Prefers {@see Location_Provider::CAPABILITY_LIST} over
		 *              `CAPABILITY_RESOLVE_KEY` when the provider declares
		 *              both, and added the ancestor-membership guard (#551
		 *              round 2 / #553).
		 *
		 * @param Location_Record $settlement
		 *
		 * @return Location_Record|null
		 */
		private function region_ancestor_of( Location_Record $settlement ): ?Location_Record {
			$candidate_keys = $this->region_candidate_keys( $settlement );
			$provider       = $this->get_registered_provider( $settlement->provider_id() );

			if ( null === $provider ) {
				return null;
			}

			$capabilities = $provider->get_capabilities();
			$region       = null;

			if ( in_array( Location_Provider::CAPABILITY_LIST, $capabilities, true ) ) {
				$region = $this->region_ancestor_via_dictionary( $provider, $settlement->country(), $candidate_keys );
			}

			if ( null === $region && in_array( Location_Provider::CAPABILITY_RESOLVE_KEY, $capabilities, true ) ) {
				foreach ( $candidate_keys as $candidate_key ) {
					$region = $this->cached_region_lookup( $provider, $candidate_key );

					if ( null !== $region ) {
						break;
					}
				}
			}

			// The guard (#553): never surface a region the settlement does not
			// actually descend from, regardless of which path produced it. Asked
			// through {@see Location_Record::is_within()} rather than against the
			// raw ancestor set, so a settlement that IS its own region (issue
			// #707) passes it while a genuinely unrelated region still cannot.
			return null !== $region && $settlement->is_within( $region->key() ) ? $region : null;
		}

		/**
		 * The keys that could name `$settlement`'s REGION: its published
		 * ancestors, then its OWN key (issue #707).
		 *
		 * The own key is a real candidate because for a city of federal
		 * significance the settlement and the region ARE one entity with one
		 * key. Measured live against DaData across its nine countries: Moscow,
		 * Saint Petersburg, Sevastopol and Baikonur all return
		 * `region_fias_id === fias_id`, and
		 * {@see \Woodev\Framework\Shipping\Location\Providers\Dadata_Provider}
		 * drops an ancestor equal to the row's own id ON PURPOSE — its own
		 * docblock says that identity "is answered by is_within() separately,
		 * never carried twice over". So such a record publishes NO ancestors at
		 * all, and the pre-#707 `[] === $ancestors` early return meant its
		 * region could never be derived. It is not a Russian edge case either:
		 * the same collapse hits 5 of 8 measured Belarusian cities, 5 of 8
		 * Kazakh and 3 of 7 Uzbek ones.
		 *
		 * The own key is offered ONLY when the ancestor set is empty, and that
		 * narrowness is deliberate in both directions:
		 *
		 * - It is exactly the measured mechanism. The self-key is dropped by the
		 *   provider, so a collapsed record has nothing else left; a record that
		 *   DOES publish ancestors already names its region among them.
		 * - Offering it alongside real ancestors would cost a second live
		 *   provider call whenever the first candidate throws — {@see
		 *   self::cached_region_lookup()} deliberately never caches a failure, so
		 *   the loop would move on and ask again in the same request. That
		 *   regression was caught by
		 *   `test_region_ancestor_derivation_is_never_cached_when_resolve_key_throws`.
		 *
		 * A record that is BOTH collapsed and publishes some other ancestor (a
		 * district, say) would still not derive its region here. That shape was
		 * not observed in the live measurement, so it is left unhandled rather
		 * than speculated at; it would show up as a missing region, never as a
		 * wrong one, because the {@see self::region_ancestor_of()} guard refuses
		 * anything the settlement is not within.
		 *
		 * @since 2.0.2
		 *
		 * @param Location_Record $settlement Settlement-level record to derive from.
		 *
		 * @return string[] Candidate keys — published ancestors, or the record's own key.
		 */
		private function region_candidate_keys( Location_Record $settlement ): array {
			$ancestors = $settlement->ancestors();

			return [] === $ancestors ? [ $settlement->key() ] : $ancestors;
		}

		/**
		 * Resolves `$key` through `$provider` and answers it back ONLY when it
		 * is itself region-level — cached in a SITE-WIDE transient (issue #551),
		 * never per-customer/session: which ancestor key is a region is a fact
		 * about the PROVIDER's own dictionary, identical for every customer, so
		 * a session-scoped cache (the shape {@see Location_Resolution_Cache}
		 * uses for its own, genuinely per-plugin-per-customer answer) would
		 * needlessly re-ask the provider once per new guest session.
		 *
		 * A cache is required here, not optional: {@see Location_Provider::resolve_key()}'s
		 * own contract is explicitly "re-fetched, not cached" (that method's own
		 * docblock), and this is called from the lazy default-locality trigger
		 * that every guest checkout render (and every `/suggest`/`/select` call)
		 * routes through — an uncached call here would mean a live provider
		 * request on every single page load.
		 *
		 * A THROW from `resolve_key()` (unconfigured, a transport failure, a
		 * malformed payload — see that method's own docblock) is NEVER cached,
		 * mirroring {@see Popular_Settlement_Verifier::verify_entry()}'s own
		 * discipline for this exact same call: a transient failure must retry
		 * on the very next request, not calcify into "no region" for a whole
		 * cache lifetime.
		 *
		 * @since 2.0.2
		 *
		 * @param Location_Provider $provider The provider that owns `$key`.
		 * @param string            $key      A locality key `$provider` previously produced.
		 *
		 * @return Location_Record|null
		 */
		private function cached_region_lookup( Location_Provider $provider, string $key ): ?Location_Record {
			$transient_key = self::REGION_ANCESTOR_CACHE_PREFIX . md5( $key );
			$cached        = get_transient( $transient_key );

			if ( is_array( $cached ) ) {
				return [] === $cached ? null : Location_Record::from_array( $cached );
			}

			try {
				$resolved = $provider->resolve_key( $key );
			} catch ( \Throwable $exception ) {
				return null; // Never cached — see this method's own docblock.
			}

			$is_region = null !== $resolved && Location_Record::LEVEL_REGION === $resolved->level();

			/**
			 * Filters {@see Location_Service::cached_region_lookup()}'s cache TTL,
			 * in seconds (issue #551) — same shape as
			 * {@see Location_Resolution_Cache::FILTER_TTL}.
			 *
			 * @since 2.0.2
			 *
			 * @param int $ttl Seconds; `DAY_IN_SECONDS` default — a provider's
			 *                 region dictionary changes on the order of years,
			 *                 not requests (matching the bundled test-rig CDEK
			 *                 fixture's own internal dictionary cache TTL).
			 */
			$ttl = (int) apply_filters( self::FILTER_REGION_ANCESTOR_CACHE_TTL, DAY_IN_SECONDS );

			set_transient( $transient_key, $is_region ? $resolved->to_array() : [], max( 0, $ttl ) );

			return $is_region ? $resolved : null;
		}

		/**
		 * Finds `$settlement`'s region ancestor by checking `$provider`'s WHOLE
		 * region dictionary for `$country` against `$ancestors` (issue #551
		 * round 2) — the {@see Location_Provider::CAPABILITY_LIST} path
		 * preferred over the single-key {@see self::cached_region_lookup()}
		 * path in {@see self::region_ancestor_of()}.
		 *
		 * A `list_localities()` failure degrades to "no candidate from this
		 * path" rather than propagating — {@see self::region_ancestor_of()}
		 * still has the `CAPABILITY_RESOLVE_KEY` fallback to try, and this is
		 * the SAME "provider trouble degrades, never breaks the caller"
		 * discipline {@see self::cached_region_lookup()} already applies to
		 * its own provider call.
		 *
		 * @since 2.0.2
		 *
		 * @param Location_Provider $provider  The settlement's own provider.
		 * @param string            $country   The settlement's own country.
		 * @param string[]          $ancestors The settlement's published ancestor keys.
		 *
		 * @return Location_Record|null
		 */
		private function region_ancestor_via_dictionary( Location_Provider $provider, string $country, array $ancestors ): ?Location_Record {
			foreach ( $this->cached_region_dictionary( $provider, $country ) as $record ) {
				if ( in_array( $record->key(), $ancestors, true ) ) {
					return $record;
				}
			}

			return null;
		}

		/**
		 * The provider's whole region dictionary for `$country` — cached in a
		 * SITE-WIDE transient (issue #551 round 2), same reasoning as
		 * {@see self::cached_region_lookup()}: which regions exist in a
		 * provider's dictionary is a fact about the PROVIDER, identical for
		 * every customer.
		 *
		 * A THROW from {@see Location_Provider::list_localities()} is NEVER
		 * cached and propagates as an EMPTY result here (never cached either) —
		 * mirroring {@see self::cached_region_lookup()}'s own never-cache-a-
		 * failure discipline, but degrading to `[]` rather than re-throwing:
		 * this is one of two derivation paths {@see self::region_ancestor_of()}
		 * tries, and a `list_localities()` failure must fall through to the
		 * `resolve_key()` path rather than aborting the whole derivation.
		 *
		 * @since 2.0.2
		 *
		 * @param Location_Provider $provider The provider whose dictionary to fetch.
		 * @param string            $country  ISO-3166 alpha-2.
		 *
		 * @return Location_Record[]
		 */
		private function cached_region_dictionary( Location_Provider $provider, string $country ): array {
			$transient_key = self::REGION_DICTIONARY_CACHE_PREFIX . md5( $provider->get_id() . '|' . $country );
			$cached        = get_transient( $transient_key );

			if ( is_array( $cached ) ) {
				return array_map( [ Location_Record::class, 'from_array' ], $cached );
			}

			try {
				$records = $provider->list_localities( Location_Scope::for_country( $country, Location_Record::LEVEL_REGION ) );
			} catch ( \Throwable $exception ) {
				return []; // Never cached — see this method's own docblock.
			}

			/** This filter is documented in {@see self::cached_region_lookup()}. */
			$ttl = (int) apply_filters( self::FILTER_REGION_ANCESTOR_CACHE_TTL, DAY_IN_SECONDS );

			set_transient(
				$transient_key,
				array_map( static fn ( Location_Record $record ): array => $record->to_array(), $records ),
				max( 0, $ttl )
			);

			return $records;
		}

		/**
		 * Gets the customer's record AT a specific chain level — e.g. the
		 * settlement the customer actually picked, even when an address is
		 * `current` (#334: `Provider_Selection_Scope::current_locality()` is
		 * built on top of exactly this, spec §5).
		 *
		 * Routed through {@see self::get_customer_record()} first (via
		 * {@see self::get_customer_chain()}) for the same lazy-default-trigger
		 * reason documented there.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Added the optional `$for_country` parameter, threaded
		 *              through to {@see self::get_customer_chain()} (#350/#352
		 *              follow-up).
		 *
		 * @param string      $level       One of {@see Location_Record::LEVELS}.
		 * @param string|null $for_country Optional ISO-3166 alpha-2 country code — see {@see self::is_customer_record_stale()}.
		 *
		 * @return Location_Record|null `null` for an unknown level string, or a
		 *                               level the customer has not (yet) picked.
		 */
		public function get_customer_record_at( string $level, ?string $for_country = null ): ?Location_Record {
			$chain = $this->get_customer_chain( $for_country );

			if ( null === $chain || ! isset( $chain['records'][ $level ] ) ) {
				return null;
			}

			return $chain['records'][ $level ];
		}

		/**
		 * Reads the customer's stored chain and gates it against staleness in
		 * one step, projected down to {@see Customer_Location_Store::get()}'s
		 * own entry shape (the record AT the gated chain's own `current`
		 * level) — the single read path both {@see self::get_customer_record()}
		 * and its post-write re-read share.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Added the optional `$for_country` parameter, threaded
		 *              through to {@see self::gate_chain()} (#350/#352
		 *              follow-up).
		 *
		 * @param string|null $for_country Optional ISO-3166 alpha-2 country code — see {@see self::is_customer_record_stale()}.
		 *
		 * @return array{record: Location_Record, implicit: bool, saved_at: int}|null `null` when nothing is stored, or nothing SURVIVES the gate.
		 */
		private function gated_current_entry( ?string $for_country = null ): ?array {
			$chain = $this->customer_store->get_chain();

			if ( null === $chain ) {
				return null;
			}

			$gated = $this->gate_chain( $chain, $for_country );

			if ( null === $gated ) {
				return null;
			}

			return [
				'record'   => $gated['records'][ $gated['current'] ],
				'implicit' => $gated['implicit'],
				'saved_at' => $gated['saved_at'],
			];
		}

		/**
		 * Filters a raw stored chain down to the records that are still VALID
		 * to serve on THIS read (#346/#333) — a record whose owning provider or
		 * country has moved out from under it since it was written is STALE,
		 * and a stale record is treated as ABSENT, never re-resolved (operator
		 * decision: "считать отсутствующей"). See
		 * {@see self::is_customer_record_stale()} for the two staleness rules
		 * this applies per record.
		 *
		 * Gated in CASCADE ORDER ({@see Location_Record::LEVELS}), not
		 * independently per level (adversarial review finding, s78): once a
		 * level is dropped as stale, every DEEPER level is dropped too, even
		 * one that would individually still pass. A surviving record must
		 * have unbroken surviving ancestry — this mirrors
		 * {@see Customer_Location_Store::rebuild_chain()}'s own invariant
		 * (an ancestor only enters a rebuilt chain when the new record is
		 * actually `is_within()` it), which a chain gated level-by-level
		 * could otherwise violate: dropping a stale `settlement` while
		 * keeping a surviving `address` would hand back `{address: …}` with
		 * `current = address` — an address with no settlement above it,
		 * a shape `rebuild_chain()` would never itself produce and the
		 * cascade model `region > settlement > address` does not permit.
		 *
		 * The gate re-applies on EVERY read and never writes anything back —
		 * the stored blob is left exactly as it is, staleness or not. A real
		 * "forget" path for a permanently-stale blob (so it stops being
		 * re-evaluated, and re-served as `implicit` history, on every future
		 * request) is still missing; tracked separately as #356 rather than
		 * folded into this read-side fix, which the operator scoped to
		 * READING only ("Плюс почини сигнал" — the second half of that same
		 * decision is Part 2 of this change, not a write).
		 *
		 * `current` is recomputed to the DEEPEST surviving level
		 * ({@see Location_Record::LEVELS} cascade order) rather than trusting
		 * the stored `current` pointer — a record dropped out from under that
		 * pointer must not leave the gated chain pointing at a level no longer
		 * present. This mirrors {@see Customer_Location_Store::rebuild_chain()}'s
		 * own invariant that `current` always names the deepest record in the
		 * chain.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Gates in cascade order and drops every descendant of a
		 *              dropped ancestor, rather than filtering each level
		 *              independently (adversarial review finding, s78) — see
		 *              above.
		 * @since 2.0.2 Added the optional `$for_country` parameter, threaded
		 *              through to {@see self::is_customer_record_stale()}
		 *              (#350/#352 follow-up).
		 *
		 * @param array{records: array<string, Location_Record>, current: string, implicit: bool, saved_at: int} $chain       Raw stored chain.
		 * @param string|null                                                                                    $for_country Optional ISO-3166 alpha-2 country code — see {@see self::is_customer_record_stale()}.
		 *
		 * @return array{records: array<string, Location_Record>, current: string, implicit: bool, saved_at: int}|null `null` when NOTHING survives — the caller must then treat this exactly like an empty store.
		 */
		private function gate_chain( array $chain, ?string $for_country = null ): ?array {
			$records = [];
			$broken  = false;

			foreach ( Location_Record::LEVELS as $level ) {
				if ( ! isset( $chain['records'][ $level ] ) ) {
					continue;
				}

				// City mode asks no region in a country with listed places (spec §4.2), so a stored
				// one is not part of the chain the checkout shows there — skipped without breaking
				// the levels below it.
				if ( Location_Record::LEVEL_REGION === $level && $this->checkout_view_lists_places() && $this->settlement_choices_narrow_this_read( $for_country ?? $this->customer_shipping_country() ) ) {
					continue;
				}

				if ( $broken || $this->is_customer_record_stale( $chain['records'][ $level ], $for_country ) ) {
					// Once an ancestor is stale, every deeper level is stale
					// too by construction — its ancestry is broken even if
					// it would individually still pass the gate.
					$broken = true;
					continue;
				}

				$records[ $level ] = $chain['records'][ $level ];
			}

			$records = $this->with_single_place_settlement( $records, $for_country );

			if ( [] === $records ) {
				return null;
			}

			$current = $chain['current'];

			if ( ! isset( $records[ $current ] ) ) {
				foreach ( array_reverse( Location_Record::LEVELS ) as $level ) {
					if ( isset( $records[ $level ] ) ) {
						$current = $level;
						break;
					}
				}
			}

			return [
				'records'  => $records,
				'current'  => $current,
				'implicit' => $chain['implicit'],
				'saved_at' => $chain['saved_at'],
			];
		}

		/**
		 * Puts a country's single city-mode place above a stored house that has no settlement (#1642).
		 *
		 * Such a chain was found on the rig: a KZ house, no settlement. With one listed place the
		 * City is fixed text and there is nothing to pick, so the address lock never lifted and the
		 * #531 placement guard had no settlement to accept. The place is added only when the house
		 * stands in it ({@see Location_Record::is_within()}, or the cross-provider proof
		 * {@see Location_Record::is_same_locality_as()} that the store's own chain rebuild uses, and the
		 * house names the place's own locality, so a house of the parent city is not in its nested town); with
		 * several places the customer picks one, and a house of another locality is left as it is.
		 * Nothing is written back: the read serves the chain the cascade expects.
		 *
		 * @since 2.0.26
		 *
		 * @param array<string, Location_Record> $records     Gated records, in cascade order.
		 * @param string|null                    $for_country See {@see self::is_customer_record_stale()}.
		 *
		 * @return array<string, Location_Record>
		 */
		private function with_single_place_settlement( array $records, ?string $for_country ): array {
			$address = $records[ Location_Record::LEVEL_ADDRESS ] ?? null;

			if ( null === $address || isset( $records[ Location_Record::LEVEL_SETTLEMENT ] ) || ! $this->has_settlement_choices() ) {
				return $records;
			}

			$listed = $this->listed_records_for( $address->country() );

			if ( 1 !== count( $listed ) ) {
				return $records;
			}

			$place = $listed[0];

			if ( ( ! $address->is_within( $place->key() ) && ! ( $address->is_same_locality_as( $place ) && $address->names_locality( $place->own_locality_name() ) ) ) || $this->is_customer_record_stale( $place, $for_country ) ) {
				return $records;
			}

			$ordered = [];

			foreach ( Location_Record::LEVELS as $level ) {
				if ( Location_Record::LEVEL_SETTLEMENT === $level ) {
					$ordered[ $level ] = $place;
				} elseif ( isset( $records[ $level ] ) ) {
					$ordered[ $level ] = $records[ $level ];
				}
			}

			return $ordered;
		}

		/**
		 * Whether a stored customer record is STALE (#346/#333) — must be read
		 * as ABSENT by {@see self::gate_chain()} even though it is still on
		 * disk. Any one of the rules below is sufficient on its own.
		 *
		 * (a) PROVIDER OWNERSHIP moved (#333): {@see self::provider_for_level()}
		 * — the same D15 chain walk (active provider -> bundled fallback ->
		 * nobody) every OTHER read of "who serves this level" already goes
		 * through — no longer resolves to the SAME provider that produced this
		 * record. This is deliberately NOT "the shop's active provider
		 * changed": `provider_for_level()` itself falls back to the bundled
		 * provider when the active one does not serve the level, so a record
		 * the BUNDLED provider produced stays valid for as long as the bundled
		 * provider remains the one the D15 chain actually resolves for that
		 * level — only a change in WHICH provider is the resolved OWNER drops
		 * it. A level nobody serves at all (`provider_for_level()` -> `null`)
		 * is stale too — there is no owner left to vouch for it.
		 *
		 * (b) COUNTRY moved (#346): the record's own {@see Location_Record::country()}
		 * no longer matches the country of authority for this read, as
		 * `$for_country` (when given) or {@see self::customer_shipping_country()}
		 * resolves it — switching the checkout country used to republish the
		 * stale record with nothing catching it. There is deliberately no
		 * "unknown country" escape here (operator correction, s79):
		 * {@see self::customer_shipping_country()} ALWAYS answers something —
		 * the same checkout-field -> store-setting -> `RU` floor
		 * {@see self::resolve_default_country()} already guarantees — so an
		 * "undeterminable" state this rule would need to special-case simply
		 * does not exist, and a caller-supplied `$for_country` (already
		 * normalized ISO-3166 by the caller — see `$for_country` below) is
		 * never empty either.
		 *
		 * (c) NATIVE ADDRESS moved (SP-11 C-1, #1087; classic placement #1381) — Store API
		 * requests and classic order placement, never a classic `update_order_review`
		 * ({@see self::native_address_value()}, {@see self::native_address_disagrees()}):
		 * the record names a settlement the
		 * customer's native shipping city no longer names ({@see self::native_shipping_city()},
		 * {@see self::record_names_city()}), or belongs to a region the native shipping
		 * state is not ({@see self::native_shipping_state()}, {@see self::record_state_code()})
		 * — the same city in another region is a different place. The block checkout
		 * writes the record and the native address through two unordered requests, and a
		 * guest's session is a last-writer-wins blob, so a `/forget` can be lost or arrive
		 * late; this rule is what keeps a carrier from rating — and an order from being
		 * placed against — a locality the address form no longer shows. Like (a) and (b)
		 * it only READS.
		 *
		 * (d) NOT LISTED (city mode spec §4.4, 2.0.26) — checkout VIEW reads only
		 * ({@see self::in_checkout_view()}): while city mode lists places
		 * ({@see self::get_settlement_choices()}), a settlement record that is none of them —
		 * a returning customer's Тула — is read as absent, so the checkout shows the
		 * placeholder, or the single place as the fixed default. Presentation, not validation:
		 * rating, the My Account suggestion scope and order placement keep the record, the
		 * stored blob is kept and nothing is refused at submit.
		 *
		 * `$for_country` (optional, #350/#352 follow-up — call-site-aware
		 * country authority): when given, rule (b) compares against IT
		 * instead of the ambient {@see self::customer_shipping_country()}.
		 * A REST read that already carries its own normalized `country`
		 * request param (`/suggest`, `/list` — see
		 * {@see \Woodev\Framework\Shipping\Rest_Api\Location_Controller::build_scope()})
		 * is a STRONGER authority for that one request than WooCommerce's
		 * ambient customer object, which can disagree with it (a fresh
		 * guest's shipping country resolves through
		 * `wc_get_customer_default_location()`'s geolocation fallback, which
		 * lands on a hardcoded `US` for a non-routable IP — gotcha
		 * `wc-customer-default-location-geolocation-fallback` — entirely
		 * independent of what country the CURRENT request is actually
		 * asking about). Omitted (`null`, the default): behaves EXACTLY as
		 * before this parameter was added — the checkout-render and pickup
		 * paths, where the ambient WooCommerce customer IS the right
		 * authority, are unaffected.
		 *
		 * `protected` (not `private`) as a test seam, same discipline as
		 * {@see self::customer_shipping_country()} right below it: a test file
		 * whose fixtures are not ABOUT staleness at all (e.g. `PickupHandlerTest`,
		 * `ProviderSelectionScopeTest`) can override this to bypass the D15
		 * provider-ownership/country machinery entirely rather than being forced
		 * to open the real provider registry gate for every fixture record it
		 * builds.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Added the optional `$for_country` parameter (#350/#352
		 *              follow-up) so a call-site with its own stronger country
		 *              authority (a REST request's own `country` param) is no
		 *              longer forced through the ambient customer object.
		 * @since 2.0.2 Added rule (c): in a Store API request a record whose
		 *              settlement the native shipping city no longer names is
		 *              stale (SP-11 C-1, #1087) — and so is one whose region maps to
		 *              a WooCommerce state other than the native shipping state.
		 * @since 2.0.15 Rule (c) also applies during classic order placement
		 *              (`wc-ajax=checkout` and the no-JS form post, #1381), judged by the
		 *              POSTED delivery address — not `WC()->customer`, which WooCommerce syncs
		 *              only in `update_session()` — compared by name plus
		 *              region; a classic `update_order_review` is still exempt.
		 *
		 * @param Location_Record $record      Stored record to check.
		 * @param string|null     $for_country Optional ISO-3166 alpha-2 country
		 *                                     code to check rule (b) against
		 *                                     instead of the ambient
		 *                                     {@see self::customer_shipping_country()}.
		 *
		 * @return bool
		 */
		protected function is_customer_record_stale( Location_Record $record, ?string $for_country = null ): bool {
			$owner = $this->provider_for_level( $record->level(), $record->country() );

			if ( null === $owner || $owner->get_id() !== $record->provider_id() ) {
				return true;
			}

			if ( $this->is_outside_settlement_choices( $record ) ) {
				return true;
			}

			$country = $for_country ?? $this->customer_shipping_country();

			if ( $country !== $record->country() ) {
				return true;
			}

			return $this->native_address_disagrees( $record );
		}

		/**
		 * The city of the delivery address THIS request is authoritative about — the one a saved
		 * record must agree with under rule (c) of {@see self::is_customer_record_stale()} — or `null`
		 * when the rule does not apply.
		 *
		 * Which address that is depends on the kind of request ({@see self::native_address_value()}):
		 * in a WooCommerce Store API request (`/wc/store/…`: what the Cart and Checkout blocks rate and
		 * place an order through) it is the customer's native shipping address, which the request itself
		 * carries or has already synced into `WC()->customer` (SP-11 C-1, #1087); during classic order
		 * placement it is the POSTED form (#1381). In both the address form is the one thing the customer
		 * sees and edits, and the saved record is written by a SEPARATE request the framework cannot
		 * order against it — so a record that no longer names that city must not be rated or paid against.
		 *
		 * It deliberately does NOT apply to a classic refresh (`update_order_review`). There the
		 * locality field IS the city field: `/location/select` saves the record first and WooCommerce
		 * learns the new city only with the next `update_checkout`, so in between — including in
		 * `/select`'s own response — the record and the customer's city legitimately differ.
		 *
		 * A blank city is `null` too: an address that names no city yet disagrees with nothing (the
		 * store's default locality rates exactly that state).
		 *
		 * `protected` as a test seam — same reasoning as {@see self::customer_shipping_country()}.
		 *
		 * @since 2.0.2
		 * @since 2.0.15 Also answers during classic order placement (#1381) — from the posted form.
		 *
		 * @return string|null Trimmed city text, or `null` when rule (c) does not apply.
		 */
		protected function native_shipping_city(): ?string {
			return $this->native_address_value( 'city' );
		}

		/**
		 * Whether `$city` — native address text — names the settlement `$record` stands for.
		 *
		 * The record's city is derived the way the Checkout Blocks chooser writes it
		 * (`recordCity()` in `src/checkout-blocks/mapping.ts`): the settlement's bare name, or the
		 * region's name for a record that IS its own region (a city of federal significance
		 * published without a settlement component). A REGION-level record names no city at all and
		 * is never judged by one.
		 *
		 * Compared through {@see Location_Record::normalize_city_name()} with the record's OWN
		 * component type — the one contract the classic comparison and the chooser
		 * (`recordNamesCity()`) share — so «рп Мостовской» names a record of type «рп» exactly as
		 * «г. Подольск» names one of type «г», and nothing the chooser keeps is dropped here.
		 *
		 * A nested record («рп Черкизово» inside «г Пушкино») names both its own locality and its
		 * parent ({@see Location_Record::names_locality()}): city mode posts «Черкизово», and a
		 * Store API request must not drop that record as stale (city mode spec §4.4).
		 *
		 * @since 2.0.2
		 * @since 2.0.26 Accepts the nested settlement's own name.
		 *
		 * @param Location_Record $record Stored record.
		 * @param string          $city   Native city text.
		 *
		 * @return bool
		 */
		private static function record_names_city( Location_Record $record, string $city ): bool {
			if ( Location_Record::LEVEL_REGION === $record->level() ) {
				return true;
			}

			if ( '' !== $record->own_locality_name() ) {
				return $record->names_locality( $city );
			}

			// A city of federal significance may be published as its own region, with no
			// settlement component — the chooser then writes the region's name as the City.
			$region = $record->region();
			$name   = null !== $region ? trim( (string) $region['name'] ) : '';

			// A record that carries no name to compare cannot be shown to disagree.
			if ( '' === $name ) {
				return true;
			}

			$type = (string) $region['type'];

			return Location_Record::normalize_city_name( $name, $type ) === Location_Record::normalize_city_name( $city, $type );
		}

		/**
		 * The state of the delivery address THIS request is authoritative about — the region half of
		 * rule (c) of {@see self::is_customer_record_stale()} — or `null` when the rule does not apply:
		 * outside a Store API request or classic order placement ({@see self::native_address_value()}),
		 * or for a blank state, which names no region and so disagrees with none.
		 *
		 * `protected` as a test seam — same reasoning as {@see self::native_shipping_city()}.
		 *
		 * @since 2.0.2
		 * @since 2.0.15 Also answers during classic order placement (#1381) — from the posted form.
		 *
		 * @return string|null Trimmed state value, or `null` when the rule does not apply.
		 */
		protected function native_shipping_state(): ?string {
			return $this->native_address_value( 'state' );
		}

		/**
		 * One part (`city` or `state`) of the delivery address rule (c) judges a saved record by, read
		 * from the source that is authoritative in THIS kind of request — or `null` when the rule does
		 * not apply, or when the part is blank (an address that names no city or region disagrees with
		 * nothing).
		 *
		 * Two kinds of request qualify:
		 *
		 * - a WooCommerce Store API request (`/wc/store/…`, the Cart and Checkout blocks): the request
		 *   itself carries or has already synced the address into `WC()->customer`, which is read
		 *   (SP-11 C-1, #1087). `is_store_api_request()` exists from WooCommerce 9.0; the Blocks adapter
		 *   starts at 9.9;
		 * - classic ORDER PLACEMENT (#1381): `WC_Checkout::process_checkout()`, which both
		 *   `wc-ajax=checkout` and the no-JS form post run, fires `woocommerce_before_checkout_process`
		 *   as its first action. Here the POSTED form is read, NOT `WC()->customer`: WooCommerce copies
		 *   the posted address into the customer only in `update_session()`, and the gate is asked
		 *   before that too (any `woocommerce_checkout_process` listener, and every calculation
		 *   `update_session()` itself runs), as well as after it —
		 *   {@see \Woodev\Framework\Shipping\Checkout\Checkout_Handler::guard_custom_settlement()}
		 *   reads the record through this very gate. Before `update_session()` the customer holds whatever the LAST
		 *   refresh saved, which under the session race of #1381 can be a city neither the form nor the
		 *   record names — judged by it, the gate hid a record the form agreed with and the guard refused
		 *   an honest pick as «not in the list» (round-2 critic finding). The posted value is what
		 *   `update_session()` is about to copy and what the rates and the order are then computed
		 *   against, so it is the one authority that holds through the whole placement request. An order
		 *   must never carry a rate or a pickup point for a city the form does not show. Detected by the
		 *   action, not by `WOOCOMMERCE_CHECKOUT`: WooCommerce defines the constant for
		 *   `update_order_review` too.
		 *
		 * A classic `update_order_review` does NOT qualify (operator decision, #1381): there the record
		 * legitimately runs ahead of the city WooCommerce holds — `/location/select` saves it first and
		 * the next refresh catches up — and in `typeahead` mode the field is still being typed while the
		 * refresh fires, so judging it there would make the rates flicker on every keystroke.
		 *
		 * @since 2.0.15
		 *
		 * @param string $part `city` or `state`.
		 *
		 * @return string|null Trimmed value, or `null` when rule (c) does not apply or the part is blank.
		 */
		private function native_address_value( string $part ): ?string {
			$woocommerce = $this->woocommerce();

			if (
				null !== $woocommerce
				&& ! empty( $woocommerce->customer )
				&& method_exists( $woocommerce, 'is_store_api_request' )
				&& $woocommerce->is_store_api_request()
			) {
				$value = 'state' === $part ? $woocommerce->customer->get_shipping_state() : $woocommerce->customer->get_shipping_city();
			} elseif ( did_action( 'woocommerce_before_checkout_process' ) > 0 ) {
				$value = $this->posted_delivery_address_value( $part );
			} else {
				return null;
			}

			$value = trim( (string) $value );

			return '' !== $value ? $value : null;
		}

		/**
		 * `$part` of the POSTED address this order is about to ship to — the same column
		 * `WC_Checkout::update_session()` copies into the customer's shipping address: `shipping_*` when
		 * the shopper ticked «ship to a different address» and the store lets them, `billing_*`
		 * otherwise ({@see \Woodev\Framework\Shipping\Pickup\Address_Target::resolve()}, the one
		 * resolution every classic consumer in this framework shares). Cleaned the way
		 * `get_posted_data()` cleans a text field; `''` when the form does not carry the field.
		 *
		 * Read straight from `$_POST` rather than through `WC()->checkout()->get_posted_data()`: that
		 * walks every checkout field and runs every per-field filter, while this gate is consulted on
		 * every stored-record read of the request. The one case where the two can differ — a cart that
		 * needs no shipping address, where WooCommerce copies billing over a ticked box — rates nothing,
		 * so the column choice is moot there.
		 *
		 * @since 2.0.15
		 *
		 * @param string $part `city` or `state` — the posted field's suffix.
		 *
		 * @return string
		 */
		private function posted_delivery_address_value( string $part ): string {
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verified the checkout nonce before firing `woocommerce_before_checkout_process`, the only time this is read.
			$section = \Woodev\Framework\Shipping\Pickup\Address_Target::resolve( ! empty( $_POST['ship_to_different_address'] ) );

			return (string) wc_clean( (string) wp_unslash( $_POST[ "{$section}_{$part}" ] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated
			// phpcs:enable WordPress.Security.NonceVerification.Missing
		}

		/**
		 * The live `WooCommerce` instance, or `null` when it is not loaded.
		 *
		 * `protected` as a test seam — same shape and reasoning as
		 * {@see Customer_Location_Store::session()}: a probe overrides this one line rather than `WC()`
		 * needing to be a real function in the unit-test process.
		 *
		 * @since 2.0.15
		 *
		 * @return \WooCommerce|null
		 */
		protected function woocommerce() {
			if ( ! function_exists( 'WC' ) ) {
				return null;
			}

			$woocommerce = WC();

			return is_object( $woocommerce ) ? $woocommerce : null;
		}

		/**
		 * `$country`'s FINAL `woocommerce_states` list (code => label) — what the core State
		 * control offers and what the Checkout Blocks chooser reads as `countryData[ country ].states`.
		 *
		 * `protected` as a test seam.
		 *
		 * @since 2.0.2
		 *
		 * @param string $country ISO-3166 alpha-2 country code.
		 *
		 * @return array<int|string, string>
		 */
		protected function native_states( string $country ): array {
			if ( ! function_exists( 'WC' ) || empty( WC()->countries ) ) {
				return [];
			}

			$states = WC()->countries->get_states( $country );

			return is_array( $states ) ? $states : [];
		}

		/**
		 * Whether the customer's native shipping address DISAGREES with `$record` — rule (c) of
		 * {@see self::is_customer_record_stale()}: its city no longer names the record's settlement,
		 * or its state is a different region than the one the record belongs to.
		 *
		 * The region half only speaks when it can vouch for both sides: the record's region maps
		 * to exactly one option of the country's state list ({@see self::record_state_code()}) AND
		 * the native state is not blank. Anything less is «unknown», never «disagrees».
		 *
		 * @since 2.0.2
		 *
		 * @param Location_Record $record Stored record.
		 *
		 * @return bool
		 */
		private function native_address_disagrees( Location_Record $record ): bool {
			$city = $this->native_shipping_city();

			if ( null !== $city && ! self::record_names_city( $record, $city ) ) {
				return true;
			}

			$state = $this->native_shipping_state();

			if ( null === $state ) {
				return false;
			}

			$code = $this->record_state_code( $record );

			return null !== $code && $code !== $state;
		}

		/**
		 * The WooCommerce state code `$record`'s region stands for, or `null` when it cannot be
		 * told — the PHP mirror of `matchState()` in `src/checkout-blocks/mapping.ts`, which is
		 * what the Checkout Blocks chooser writes into the native State control. Same candidates
		 * (the region's name; the settlement's only when the record carries no region — a city of
		 * federal significance), same two passes, strictest first (the folded name, then the folded
		 * name without type words), same refusal to choose between two options that both match.
		 *
		 * `null` too when the region field is removed: the shopper can neither see nor fix a
		 * native state there, so it is not evidence of anything (the chooser does not write or
		 * watch it either).
		 *
		 * @since 2.0.2
		 *
		 * @param Location_Record $record Stored record.
		 *
		 * @return string|null
		 */
		private function record_state_code( Location_Record $record ): ?string {
			if ( $this->is_region_field_removed() ) {
				return null;
			}

			$states = $this->native_states( $record->country() );

			if ( [] === $states ) {
				return null;
			}

			$component = $record->region();
			$name      = null !== $component ? trim( (string) $component['name'] ) : '';

			if ( '' === $name ) {
				$component = $record->settlement();
				$name      = null !== $component ? trim( (string) $component['name'] ) : '';
			}

			foreach ( [ false, true ] as $drop_type_words ) {
				$wanted = self::fold_region_name( $name, $drop_type_words );

				if ( '' === $wanted ) {
					continue;
				}

				$hits = [];

				foreach ( $states as $code => $label ) {
					if ( self::fold_region_name( (string) $label, $drop_type_words ) === $wanted || self::fold_region_name( (string) $code, $drop_type_words ) === $wanted ) {
						$hits[] = (string) $code;
					}
				}

				if ( 1 === count( $hits ) ) {
					return $hits[0];
				}

				// Two options for one name is ambiguous — nothing to vouch for.
				if ( count( $hits ) > 1 ) {
					return null;
				}
			}

			return null;
		}

		/**
		 * The WooCommerce state code `$record`'s region stands for — {@see self::record_state_code()} for callers
		 * outside this class (the city limit asks it to tell whether a stored city lies in a shipping zone's regions).
		 *
		 * @since 2.0.2
		 *
		 * @param Location_Record $record Stored record.
		 *
		 * @return string|null `null` when it cannot be told.
		 */
		public function wc_state_code_for_record( Location_Record $record ): ?string {
			return $this->record_state_code( $record );
		}

		/**
		 * Case-folded, `ё`→`е`, punctuation-free form of a region name, optionally with the
		 * administrative type words dropped — `foldRegionName()` / `normalizeRegionName()` of
		 * `src/checkout-blocks/mapping.ts`, token for token.
		 *
		 * @since 2.0.2
		 *
		 * @param string $name            Raw region name, state label or state code.
		 * @param bool   $drop_type_words Whether {@see self::REGION_TYPE_WORDS} are dropped.
		 *
		 * @return string
		 */
		private static function fold_region_name( string $name, bool $drop_type_words ): string {
			$name   = str_replace( 'ё', 'е', mb_strtolower( $name ) );
			$name   = (string) preg_replace( '/[^\p{L}\p{N}\s]/u', ' ', $name );
			$tokens = preg_split( '/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY );
			$tokens = is_array( $tokens ) ? $tokens : [];

			if ( $drop_type_words ) {
				$tokens = array_filter( $tokens, static fn( string $token ): bool => ! in_array( $token, self::REGION_TYPE_WORDS, true ) );
			}

			return implode( ' ', $tokens );
		}

		/**
		 * A fingerprint of the customer's EXPLICITLY chosen locality — `''` when there is none.
		 *
		 * What a shipping-rate cache must be keyed by on top of the destination: two requests with
		 * the same native address but a different chosen record are rated differently by a carrier
		 * that reads the record. Read RAW from the store — never through {@see self::get_customer_record()} —
		 * so asking for it can neither trigger the lazy default-locality lookup nor change with it:
		 * an implicit record (the store's own default) is `''`, exactly like no record, because a
		 * rate calculation for «no record» resolves that same default itself.
		 *
		 * Rule (c) of {@see self::is_customer_record_stale()} is applied, in cascade order like
		 * {@see self::gate_chain()}: a record this request will not rate by does not key its rates
		 * either. Without that, a Store API request that ignored the record and a classic request
		 * that used it would share one cache entry for the same destination.
		 *
		 * @since 2.0.2
		 *
		 * @return string
		 */
		public function get_customer_provenance(): string {
			$chain = $this->customer_store->get_chain();

			if ( null === $chain || $chain['implicit'] ) {
				return '';
			}

			$provenance = '';

			foreach ( Location_Record::LEVELS as $level ) {
				if ( ! isset( $chain['records'][ $level ] ) ) {
					continue;
				}

				$record = $chain['records'][ $level ];

				if ( $this->native_address_disagrees( $record ) ) {
					break;
				}

				$provenance = $record->provider_id() . ':' . $record->key();
			}

			return $provenance;
		}

		/**
		 * The city WooCommerce already holds for the customer — shipping first, then billing
		 * (logged-in user meta is loaded into the same `WC()->customer` object). Empty when
		 * the customer has none, which is the only state the store's default locality may
		 * fill (#1075). The location record is one per customer, shared by both addresses,
		 * so a saved city on either address is enough to keep the default off.
		 *
		 * `protected` as a test seam — same reasoning as {@see self::customer_shipping_country()}.
		 *
		 * @since 2.0.2
		 *
		 * @return string Trimmed city text, or '' when none is saved.
		 */
		protected function customer_saved_city(): string {
			if ( ! function_exists( 'WC' ) || empty( WC()->customer ) ) {
				return '';
			}

			$customer = WC()->customer;

			foreach ( [ $customer->get_shipping_city(), $customer->get_billing_city() ] as $city ) {
				$city = trim( (string) $city );

				if ( '' !== $city ) {
					return $city;
				}
			}

			return '';
		}

		/**
		 * The city WooCommerce holds for the customer — the public face of
		 * {@see self::customer_saved_city()}, for the checkout config's «saved city, no record»
		 * signal (#1075). `''` for a saved city city mode ignores ({@see self::saved_city_for_checkout()}).
		 *
		 * @since 2.0.2
		 * @since 2.0.26 Applies city mode's saved-city rule.
		 *
		 * @return string Trimmed city text, or '' when none is saved.
		 */
		public function get_saved_city(): string {
			return $this->saved_city_for_checkout();
		}

		/**
		 * The display name of the region (WooCommerce state) of the address whose city
		 * {@see self::customer_saved_city()} returns — shipping first, then billing. Used only
		 * to narrow several same-named candidates (#1075), so an unknown state is `''`.
		 *
		 * `protected` as a test seam — same reasoning as {@see self::customer_saved_city()}.
		 *
		 * @since 2.0.2
		 *
		 * @return string
		 */
		protected function customer_saved_region_name(): string {
			if ( ! function_exists( 'WC' ) || empty( WC()->customer ) ) {
				return '';
			}

			$customer = WC()->customer;

			foreach ( [ 'shipping', 'billing' ] as $address ) {
				if ( '' === trim( (string) $customer->{"get_{$address}_city"}() ) ) {
					continue;
				}

				$country = strtoupper( trim( (string) $customer->{"get_{$address}_country"}() ) );
				$state   = trim( (string) $customer->{"get_{$address}_state"}() );
				$states  = '' !== $country && ! empty( WC()->countries ) ? WC()->countries->get_states( $country ) : [];

				return '' === $state ? '' : (string) ( is_array( $states ) && isset( $states[ $state ] ) ? $states[ $state ] : $state );
			}

			return '';
		}

		/**
		 * Whether a saved city is resolved into a record for this customer — logged-in only
		 * (#1075): a guest's «saved» city is whatever their own session typed.
		 *
		 * `protected` as a test seam.
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		protected function resolves_saved_city(): bool {
			return is_user_logged_in();
		}

		/**
		 * The signatures of the saved cities a provider lookup found nothing unambiguous for
		 * (#1075) — the last {@see self::SAVED_CITY_MISS_LIMIT}, persisted per customer (user
		 * meta) so a non-matching city is asked once PER VALUE, however the customer flips
		 * between values; a never-tried value is not in the set and gets its one call.
		 *
		 * `protected` as a test seam.
		 *
		 * @since 2.0.2
		 *
		 * @return array<int, string>
		 */
		protected function saved_city_misses(): array {
			if ( ! is_user_logged_in() ) {
				return [];
			}

			$stored = get_user_meta( get_current_user_id(), self::SAVED_CITY_MISS_META, true );

			// A pre-round-4 value was one signature string.
			if ( is_string( $stored ) && '' !== $stored ) {
				return [ $stored ];
			}

			return is_array( $stored ) ? array_values( array_filter( $stored, 'is_string' ) ) : [];
		}

		/**
		 * Remembers `$signature` as a saved city that resolved to nothing (#1075), keeping only
		 * the last {@see self::SAVED_CITY_MISS_LIMIT} so the user meta stays bounded.
		 *
		 * @since 2.0.2
		 *
		 * @param string $signature Hash of the customer's country, region and normalized saved city.
		 *
		 * @return void
		 */
		protected function remember_saved_city_miss( string $signature ): void {
			$misses   = array_values( array_diff( $this->saved_city_misses(), [ $signature ] ) );
			$misses[] = $signature;

			$this->store_saved_city_misses( array_slice( $misses, -self::SAVED_CITY_MISS_LIMIT ) );
		}

		/**
		 * Persists the bounded miss set (#1075).
		 *
		 * `protected` as a test seam.
		 *
		 * @since 2.0.2
		 *
		 * @param array<int, string> $signatures Miss signatures, oldest first.
		 *
		 * @return void
		 */
		protected function store_saved_city_misses( array $signatures ): void {
			if ( is_user_logged_in() ) {
				update_user_meta( get_current_user_id(), self::SAVED_CITY_MISS_META, $signatures );
			}
		}

		/**
		 * Resolves the city WooCommerce holds for a LOGGED-IN customer with no location record
		 * into one (#1075, operator decision s149). Asks the settlement-level provider ONCE per
		 * saved-city value: a unique normalized-name match is persisted as the customer's own
		 * (explicit) record, so later requests need no call; no match, an ambiguous one or a
		 * provider error is remembered as a miss and the city stays plain text. Guests are not
		 * resolved. Never throws.
		 *
		 * @since 2.0.2
		 *
		 * @param string      $saved_city  The trimmed saved city.
		 * @param string|null $for_country See {@see self::get_customer_record()}.
		 *
		 * @return array{record: Location_Record, implicit: bool, saved_at: int}|null
		 */
		private function resolve_saved_city_entry( string $saved_city, ?string $for_country ): ?array {
			if ( ! $this->resolves_saved_city() ) {
				return null;
			}

			$country   = $this->customer_shipping_country();
			$region    = $this->customer_saved_region_name();
			$signature = md5( implode( '|', [ $country, self::normalize_place_name( $region ), self::normalize_place_name( $saved_city ) ] ) );

			if ( $this->saved_city_attempted === $signature ) {
				return null;
			}

			if ( in_array( $signature, $this->saved_city_misses(), true ) ) {
				$this->saved_city_attempted = $signature;

				return null;
			}

			$this->saved_city_attempted = $signature;

			$provider = $this->provider_for_level( Location_Record::LEVEL_SETTLEMENT, $country );
			$match    = null;
			$failed   = false;

			if ( null === $provider ) {
				return null;
			}

			try {
				$records = \Woodev_API_Request_Purpose::run_at_checkout(
					fn() => $provider->suggest( $saved_city, Location_Scope::for_country( $country, Location_Record::LEVEL_SETTLEMENT ) )
				);
				$match   = self::saved_city_match( (array) $records, $saved_city, $region );
			} catch ( \Throwable $exception ) {
				$failed = true;
			}

			if ( null === $match || $failed || $this->is_customer_record_stale( $match, $for_country ) ) {
				$this->remember_saved_city_miss( $signature );

				return null;
			}

			if ( $this->customer_store->set( $match, false ) ) {
				$persisted = $this->gated_current_entry( $for_country );

				if ( null !== $persisted ) {
					return $persisted;
				}
			}

			return [
				'record'   => $match,
				'implicit' => false,
				'saved_at' => time(),
			];
		}

		/**
		 * The ONE settlement among `$records` whose normalized name equals the saved city,
		 * narrowed by the saved region when several share the name; `null` when none or when
		 * the name stays ambiguous (#1075).
		 *
		 * @since 2.0.2
		 *
		 * @param array<int, mixed> $records    Candidates from `suggest()`.
		 * @param string            $saved_city The saved city text.
		 * @param string            $region     The saved region's display name, or ''.
		 *
		 * @return Location_Record|null
		 */
		private static function saved_city_match( array $records, string $saved_city, string $region ): ?Location_Record {
			$wanted  = self::normalize_place_name( $saved_city );
			$matches = [];

			foreach ( $records as $candidate ) {
				if ( ! $candidate instanceof Location_Record || Location_Record::LEVEL_SETTLEMENT !== $candidate->level() ) {
					continue;
				}

				$settlement = $candidate->settlement();
				$name       = null !== $settlement ? (string) $settlement['name'] : $candidate->label();

				if ( '' !== $wanted && self::normalize_place_name( $name ) === $wanted ) {
					$matches[ $candidate->key() ] = $candidate;
				}
			}

			if ( count( $matches ) > 1 && '' !== $region ) {
				$wanted_region = Location_Record::normalize_region_name( $region );
				$matches       = array_filter(
					$matches,
					static function ( Location_Record $candidate ) use ( $wanted_region ): bool {
						$component = $candidate->region();

						if ( null === $component || '' === $wanted_region ) {
							return false;
						}

						// Exact equality only — the record's bare name or name + its own type field.
						return Location_Record::normalize_region_name( (string) $component['name'] ) === $wanted_region
							|| Location_Record::normalize_region_name( trim( $component['name'] . ' ' . $component['type'] ) ) === $wanted_region;
					}
				);
			}

			return 1 === count( $matches ) ? reset( $matches ) : null;
		}

		/**
		 * Case, «ё» and settlement-type-prefix insensitive form of a place name («г. Бутово»,
		 * «Бутово», «БУТОВО» compare equal) — for matching only, never displayed.
		 *
		 * @since 2.0.2
		 *
		 * @param string $name Raw name.
		 *
		 * @return string
		 */
		private static function normalize_place_name( string $name ): string {
			$name = str_replace( 'ё', 'е', mb_strtolower( trim( $name ) ) );
			$name = (string) preg_replace( '/[^\p{L}\p{N}\s-]+/u', ' ', $name );
			$name = (string) preg_replace( '/^(?:(?:г|город|пгт|пос|посёлок|поселок|п|с|село|д|деревня|ст|станица|х|хутор)\s+)+/u', '', trim( $name ) );

			return trim( (string) preg_replace( '/\s+/u', ' ', $name ) );
		}

		/**
		 * The customer's shipping country — the authority
		 * {@see self::is_customer_record_stale()}'s rule (b) checks a stored
		 * record's own country against (#346). NEVER empty (operator
		 * correction, s79): reuses the SAME chain
		 * {@see self::resolve_default_country()} already embodies (checkout
		 * field -> WooCommerce store setting -> `RU`) rather than inventing a
		 * second, subtly different one — step 1 (the LIVE shipping field) is
		 * added HERE, on top of it, because `resolve_default_country()`'s own
		 * docblock is explicit that step 1 is each CALLER's job, never that
		 * method's ({@see \Woodev\Framework\Shipping\Rest_Api\Location_Controller::perform_suggest()}
		 * reads the REQUEST's own `country` param for step 1; this gate has no
		 * request to read, so it reads WooCommerce's own live session value
		 * for the customer instead — {@see \WC_Customer::get_shipping_country()},
		 * the field the checkout's own `update_checkout` AJAX call keeps
		 * current while the customer types).
		 *
		 * `protected` as a test seam — same shape and reasoning as
		 * {@see Customer_Location_Store::session()} /
		 * {@see \Woodev\Framework\Shipping\Checkout\Checkout_Handler::current_country()}:
		 * a probe overrides this single line rather than needing `WC()` to be a
		 * real function in the unit-test process (Brain Monkey's
		 * Patchwork-based `Functions\when( 'WC' )` redefinition would leak
		 * `function_exists( 'WC' )` as permanently `true` for the rest of that
		 * PHPUnit process). Deliberately reads the SHIPPING field, not billing
		 * — unlike `Checkout_Handler::current_country()`, which reads billing
		 * for ITS OWN, unrelated purpose (enhancing the country field's
		 * initial render).
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Dropped the "empty means unknown, survive rule (b)"
		 *              behaviour (operator correction, s79): that state was
		 *              never reachable — {@see self::resolve_default_country()}'s
		 *              own floor guarantees a non-empty answer, so treating an
		 *              empty LIVE field as anything other than "fall through to
		 *              that floor" was untestable dead defensiveness, not a
		 *              real case.
		 *
		 * @return string ISO-3166 alpha-2 country code (upper-case), never
		 *                empty.
		 */
		protected function customer_shipping_country(): string {
			if ( function_exists( 'WC' ) && WC()->customer ) {
				$live = strtoupper( trim( (string) WC()->customer->get_shipping_country() ) );

				if ( '' !== $live ) {
					return $live;
				}
			}

			return $this->resolve_default_country();
		}

		/**
		 * Writes the customer's location record. Thin pass-through to
		 * {@see Customer_Location_Store::set()} — see that method for the
		 * implicit/explicit precedence rule (spec D11) and the guest-session
		 * degradation (returns `false`, never a fatal, when no session is
		 * available to write into).
		 *
		 * @since 2.0.2
		 *
		 * @param Location_Record $record   The record to store.
		 * @param bool            $implicit Whether this is a default guess
		 *                                  (spec D11) rather than a real
		 *                                  customer choice.
		 *
		 * @return bool `true` when the write happened.
		 */
		public function set_customer_record( Location_Record $record, bool $implicit = false ): bool {
			$this->forget_default_resolution();

			return $this->customer_store->set( $record, $implicit );
		}

		/**
		 * Drops the instance's memoized default-locality resolution (#1025) AND the resolved
		 * default the store refused to persist ({@see self::$unpersisted_default}, #1036), so
		 * the next read of the customer record asks the provider afresh — called wherever the
		 * customer's record is written or forgotten, since the answer was computed for the
		 * state before.
		 *
		 * Safe for a just-SET record: the callers clear this BEFORE their write, and a record
		 * the store accepted is served from the store, never from this in-memory fallback.
		 *
		 * @since 2.0.2
		 *
		 * @return void
		 */
		private function forget_default_resolution(): void {
			$this->default_resolved    = false;
			$this->resolved_default    = null;
			$this->unpersisted_default = null;
		}

		/**
		 * Erases the CURRENT visitor's own location chain — issue #356 part 2. Thin
		 * pass-through to {@see Customer_Location_Store::forget()} with `null`, the
		 * same seam {@see self::set_customer_record()} above already gives
		 * {@see Customer_Location_Store::set()} — never a specific user id: this is
		 * the visitor forgetting their OWN record (their session, and their own user
		 * meta if logged in), not the WP Privacy "erase personal data" tool's
		 * per-account path (that one calls
		 * {@see Customer_Location_Store::erase_personal_data()} directly, outside
		 * this façade).
		 *
		 * @since 2.0.2
		 *
		 * @return void
		 */
		public function forget_customer_record(): void {
			$this->forget_default_resolution();
			$this->customer_store->forget( null );
		}

		/**
		 * Records that the customer's stored location is no longer a default
		 * GUESS — without changing which location it is (issue #518).
		 *
		 * The store's default-locality policy seeds a record for a customer who
		 * has picked nothing, flagged `implicit`, and spec §4.6/D11 says such a
		 * record "must never suppress a please-choose-your-locality prompt". The
		 * checkout's address lock IS such a prompt. But the pickup map mounts on
		 * that same implicit locality and lets the customer choose a point inside
		 * it — and choosing a point is evidence the locality is right, so the
		 * prompt has been answered even though the locality field was never
		 * touched (operator decision, s92).
		 *
		 * Gated on {@see self::get_customer_record()} rather than the raw store
		 * so a record the gate currently REFUSES (wrong provider or country —
		 * #346/#333/#352) is never promoted. Such a record reads as absent
		 * everywhere today; promoting it would leave a landmine for the day the
		 * provider is switched back, when a guess the customer never made would
		 * return as an explicit choice.
		 *
		 * TWO WRITES, because the served record and the STORED chain are not
		 * always the same thing — found while preparing the rig, where it is the
		 * ordinary case rather than a corner:
		 *
		 * 1. Normally the served record IS the stored chain, and
		 *    {@see Customer_Location_Store::promote_chain_to_explicit()} moves
		 *    the flag alone, preserving levels deeper than the current one.
		 * 2. But when the stored chain is EXPLICIT and the gate refuses it (the
		 *    store switched provider), {@see self::get_customer_record()} serves
		 *    a freshly resolved default instead — and that default could not be
		 *    persisted, because an implicit write is refused over an explicit
		 *    record. The stored chain then still reads `implicit === false`, so
		 *    step 1 reports "nothing to promote" and the customer's address
		 *    would lock again on the next page load despite the pickup choice.
		 *    Writing the SERVED record explicitly is correct here: the chain it
		 *    would rebuild over is one nothing can currently read anyway.
		 *
		 * Idempotent: an already-explicit served record, or no record at all,
		 * returns `false` and writes nothing, so callers need no precondition.
		 *
		 * @since 2.0.2
		 *
		 * @return bool `true` when a guess was actually promoted.
		 */
		public function promote_customer_record_to_explicit(): bool {
			$entry = $this->get_customer_record();

			if ( null === $entry || true !== $entry['implicit'] ) {
				return false;
			}

			if ( $this->customer_store->promote_chain_to_explicit() ) {
				$this->forget_default_resolution();

				return true;
			}

			return $this->set_customer_record( $entry['record'] );
		}

		/**
		 * Resolves the store-level default locality (Task 14; spec D11, §4.6):
		 * `off` -> `null`; `fixed` -> the merchant-picked record (re-resolved
		 * through the current provider first when a provider switch stranded
		 * its namespace — see {@see self::resolve_fixed_default()});
		 * `geoip` -> the active provider's `locate( $ip )` answer for the
		 * customer's IP (via `WC_Geolocation::get_ip_address()`).
		 *
		 * Called ONLY from {@see self::get_customer_record()}'s lazy trigger
		 * when the customer has no record at all yet — never proactively, and
		 * never on a request that already has one. Nothing here is stored;
		 * the caller decides whether/how to persist the result.
		 *
		 * A record from {@see self::FILTER_DEFAULT_LOCALITY} wins over the store's own policy and
		 * is served as-is — city mode's single place, picked through the active provider.
		 *
		 * @since 2.0.2
		 * @since 2.0.26 Honours {@see self::FILTER_DEFAULT_LOCALITY}.
		 *
		 * @return Location_Record|null
		 */
		public function resolve_default(): ?Location_Record {
			$filtered = $this->filtered_default_locality();

			if ( null !== $filtered ) {
				return $filtered;
			}

			$policy = $this->registry->get_default_locality_policy();

			if ( Location_Provider_Registry::DEFAULT_LOCALITY_POLICY_FIXED === $policy ) {
				return $this->resolve_fixed_default();
			}

			if ( Location_Provider_Registry::DEFAULT_LOCALITY_POLICY_GEOIP === $policy ) {
				return $this->resolve_geoip_default();
			}

			return null;
		}

		/**
		 * Gets the store's default-locality policy (spec D11, §4.6) — thin
		 * pass-through to {@see Location_Provider_Registry::get_default_locality_policy()},
		 * same facade pattern as {@see self::get_field_mode_settlement()}.
		 *
		 * Issue #536: {@see \Woodev\Framework\Shipping\Checkout\Checkout_Config::build_location_block()}
		 * reads this to decide whether the `defaultLocality` config block is
		 * worth sending at all — a customer-facing config block, so this is a
		 * PURE READ, same discipline as {@see self::resolve_fixed_default()}'s
		 * own "customer-facing getter must never mutate a store setting" rule.
		 *
		 * `fixed` whenever {@see self::FILTER_DEFAULT_LOCALITY} answers a record — the store's own
		 * setting is then not consulted (city mode spec §2).
		 *
		 * @since 2.0.2
		 * @since 2.0.26 Honours {@see self::FILTER_DEFAULT_LOCALITY}.
		 *
		 * @return string One of {@see Location_Provider_Registry::DEFAULT_LOCALITY_POLICY_OFF} /
		 *                {@see Location_Provider_Registry::DEFAULT_LOCALITY_POLICY_FIXED} /
		 *                {@see Location_Provider_Registry::DEFAULT_LOCALITY_POLICY_GEOIP}.
		 */
		public function get_default_locality_policy(): string {
			if ( null !== $this->filtered_default_locality() ) {
				return Location_Provider_Registry::DEFAULT_LOCALITY_POLICY_FIXED;
			}

			return $this->registry->get_default_locality_policy();
		}

		/**
		 * The fixed default {@see self::FILTER_DEFAULT_LOCALITY} answers for this request, or `null`.
		 *
		 * Asked for the customer's country ({@see self::customer_shipping_country()}), which the
		 * filter receives as its second argument: city mode lists places per country, so the
		 * single place of one country is not the default of another.
		 *
		 * Off while {@see self::without_settlement_choices()} runs: the filter exists for city mode,
		 * and My Account keeps the store's own policy. Off too while city mode lists no place — it
		 * has nothing to answer, and the customer's country is not looked up for nothing.
		 *
		 * @since 2.0.26
		 *
		 * @return Location_Record|null
		 */
		private function filtered_default_locality(): ?Location_Record {
			if ( self::$settlement_choices_suspended > 0 || ! $this->has_settlement_choices() ) {
				return null;
			}

			$record = apply_filters( self::FILTER_DEFAULT_LOCALITY, null, $this->customer_shipping_country() );

			return $record instanceof Location_Record ? $record : null;
		}

		/**
		 * The store-wide closed settlement choice of city mode for this request
		 * ({@see self::FILTER_SETTLEMENT_CHOICES}): the listed settlement records, deduplicated by
		 * key, and the merchant's «hide the field» flag. `records` is empty when city mode is off.
		 *
		 * Read once per request into a static, so every plugin's facade answers the same list; an
		 * answer of the wrong shape, and any entry that is not a settlement-level record, is
		 * dropped. While {@see self::without_settlement_choices()} runs it is always empty.
		 *
		 * @since 2.0.26
		 *
		 * @return array{records: Location_Record[], hide_field: bool}
		 */
		public function get_settlement_choices(): array {
			if ( self::$settlement_choices_suspended > 0 ) {
				return self::no_settlement_choices();
			}

			if ( null === self::$settlement_choices ) {
				self::$settlement_choices = self::read_settlement_choices();
			}

			return self::$settlement_choices;
		}

		/**
		 * Whether city mode lists any place right now.
		 *
		 * @since 2.0.26
		 *
		 * @return bool
		 */
		public function has_settlement_choices(): bool {
			return [] !== $this->get_settlement_choices()['records'];
		}

		/**
		 * Whether city mode lists any place in one country right now.
		 *
		 * @since 2.0.26
		 *
		 * @param string $country ISO-3166 alpha-2 country code (upper-case).
		 *
		 * @return bool
		 */
		public function has_settlement_choices_for( string $country ): bool {
			return [] !== $this->listed_records_for( $country );
		}

		/**
		 * Whether free City text names one of the listed places
		 * ({@see Location_Record::names_locality()}).
		 *
		 * @since 2.0.26
		 * @since 2.0.26 Gains `$country`: city mode lists places per country, so a city is judged
		 *               against the places of the country it belongs to.
		 *
		 * @param string $city    City text.
		 * @param string $country ISO-3166 alpha-2 country code whose places are searched; `''`
		 *                        (the default) searches the places of every country, for a caller
		 *                        that has no country.
		 *
		 * @return bool
		 */
		public function names_listed_settlement( string $city, string $country = '' ): bool {
			foreach ( $this->get_settlement_choices()['records'] as $listed ) {
				if ( '' !== $country && $country !== $listed->country() ) {
					continue;
				}

				if ( $listed->names_locality( $city ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Runs `$callback` as if city mode were off: no settlement choices, no filtered default.
		 *
		 * For a view city mode does not restrict — the My Account address form (spec §1, A11) —
		 * which otherwise shares every read of the customer's location with the checkout. Nested
		 * calls unwind correctly; a throwing callback cannot leave the suspension in force.
		 *
		 * @since 2.0.26
		 *
		 * @param callable $callback Called with no arguments.
		 *
		 * @return mixed Whatever `$callback` returns.
		 */
		public static function without_settlement_choices( callable $callback ) {
			++self::$settlement_choices_suspended;

			try {
				return $callback();
			} finally {
				--self::$settlement_choices_suspended;
			}
		}

		/**
		 * Forgets the memoised settlement choices — tests only, where one process serves many
		 * «requests».
		 *
		 * @internal
		 *
		 * @since 2.0.26
		 *
		 * @return void
		 */
		public static function reset_settlement_choices_for_tests(): void {
			self::$settlement_choices           = null;
			self::$settlement_choices_suspended = 0;
			self::$checkout_view_depth          = 0;
		}

		/**
		 * Runs `$callback` as a checkout VIEW read: the reads that build what the checkout or the
		 * cart calculator SHOWS — the only place city mode's list narrows the customer's location
		 * (spec §4.4). Inside it, a settlement the list does not name, a stored region and a saved
		 * city naming no listed place read as absent, so the field shows its placeholder or the
		 * single place as the fixed default.
		 *
		 * Everything else reads the customer's location as before city mode — rating, the
		 * `/location/suggest` scope of the My Account form, order placement and its #531 guard: the
		 * list is presentation, never a boundary, and nothing is refused at submit (K10).
		 * Nested calls unwind correctly; a throwing callback cannot leave the view in force.
		 *
		 * @since 2.0.26
		 *
		 * @param callable $callback Called with no arguments.
		 *
		 * @return mixed Whatever `$callback` returns.
		 */
		public static function in_checkout_view( callable $callback ) {
			++self::$checkout_view_depth;

			try {
				return $callback();
			} finally {
				--self::$checkout_view_depth;
			}
		}

		/**
		 * Whether this read is a checkout view read while city mode lists places in `$country` —
		 * the condition of every list-membership rule ({@see self::in_checkout_view()}). A country
		 * without listed places keeps the ordinary field, so nothing narrows there.
		 *
		 * @since 2.0.26
		 * @since 2.0.26 Per country.
		 *
		 * @param string $country ISO-3166 alpha-2 country code of the read.
		 *
		 * @return bool
		 */
		private function settlement_choices_narrow_this_read( string $country ): bool {
			return $this->checkout_view_lists_places() && [] !== $this->listed_records_for( $country );
		}

		/**
		 * Whether this is a checkout view read while city mode lists a place in ANY country — the
		 * cheap check to make before looking up the customer's country, which a read outside
		 * city mode must not need.
		 *
		 * @since 2.0.26
		 *
		 * @return bool
		 */
		private function checkout_view_lists_places(): bool {
			return self::$checkout_view_depth > 0 && $this->has_settlement_choices();
		}

		/**
		 * The listed places of one country, in the order city mode published them.
		 *
		 * @since 2.0.26
		 *
		 * @param string $country ISO-3166 alpha-2 country code.
		 *
		 * @return Location_Record[]
		 */
		private function listed_records_for( string $country ): array {
			$listed = [];

			foreach ( $this->get_settlement_choices()['records'] as $record ) {
				if ( $country === $record->country() ) {
					$listed[] = $record;
				}
			}

			return $listed;
		}

		/**
		 * Applies {@see self::FILTER_SETTLEMENT_CHOICES} and keeps only what the contract allows.
		 *
		 * @since 2.0.26
		 *
		 * @return array{records: Location_Record[], hide_field: bool}
		 */
		private static function read_settlement_choices(): array {
			$answer = apply_filters( self::FILTER_SETTLEMENT_CHOICES, self::no_settlement_choices() );

			if ( ! is_array( $answer ) || ! is_array( $answer['records'] ?? null ) ) {
				return self::no_settlement_choices();
			}

			$records = [];

			foreach ( $answer['records'] as $record ) {
				if ( $record instanceof Location_Record && Location_Record::LEVEL_SETTLEMENT === $record->level() ) {
					$records[ $record->key() ] = $record;
				}
			}

			return [
				'records'    => array_values( $records ),
				'hide_field' => true === ( $answer['hide_field'] ?? false ),
			];
		}

		/**
		 * The «city mode is off» answer.
		 *
		 * @since 2.0.26
		 *
		 * @return array{records: Location_Record[], hide_field: bool}
		 */
		private static function no_settlement_choices(): array {
			return [
				'records'    => [],
				'hide_field' => false,
			];
		}

		/**
		 * Whether this is a checkout view read ({@see self::in_checkout_view()}) while city mode
		 * lists places in the record's own country, and `$record` is a settlement that is not one
		 * of them — such a record is read as absent by the checkout view (city mode spec §4.4: a
		 * returning customer's saved Тула). A record of a country without listed places is never
		 * outside the list. Every other read keeps it: nothing is deleted or refused at submit.
		 *
		 * @since 2.0.26
		 * @since 2.0.26 Per country: judged against the places of the record's own country.
		 *
		 * @param Location_Record $record A stored or resolved record.
		 *
		 * @return bool
		 */
		private function is_outside_settlement_choices( Location_Record $record ): bool {
			if ( Location_Record::LEVEL_SETTLEMENT !== $record->level() || ! $this->settlement_choices_narrow_this_read( $record->country() ) ) {
				return false;
			}

			foreach ( $this->listed_records_for( $record->country() ) as $listed ) {
				if ( $listed->key() === $record->key() ) {
					return false;
				}
			}

			return true;
		}

		/**
		 * The saved WooCommerce city the checkout may build on ({@see self::customer_saved_city()}),
		 * or `''` when city mode makes it irrelevant to the checkout VIEW (spec §4.4,
		 * {@see self::in_checkout_view()}) — every other read gets the saved city as before.
		 *
		 * Judged against the places of the customer's country ({@see self::customer_shipping_country()}):
		 * a country without listed places keeps whatever city was saved. With one listed place that
		 * place is the fixed default whatever the customer saved, so the saved city must not block
		 * it. With several, a saved city naming none of them is ignored — the field then shows its
		 * placeholder.
		 *
		 * Outside the view one rule applies: a saved city that names the country's single place is
		 * `''`, so that place is seeded as the fixed default — the same record a checkout render
		 * seeds (#1642: the order placed after a classic live country switch).
		 *
		 * @since 2.0.26
		 * @since 2.0.26 Per country.
		 *
		 * @return string
		 */
		private function saved_city_for_checkout(): string {
			$city = $this->customer_saved_city();

			if ( '' === $city || ! $this->has_settlement_choices() ) {
				return $city;
			}

			$country = $this->customer_shipping_country();
			$listed  = $this->listed_records_for( $country );

			if ( [] === $listed ) {
				return $city;
			}

			if ( ! $this->checkout_view_lists_places() ) {
				// #1642: outside the view the saved city stands — unless it names the country's
				// single place, which is then exactly the fixed default. A classic live country
				// switch forgets the chain and the form posts that place as text; keeping the text
				// would keep the default away, and the #531 guard would refuse the order a reload
				// in that country lets through.
				// A name alone is not the place: «Киров» of the Kirov region is not the listed Kirov of
				// the Kaluga region, so a saved region must agree too — else #1075's resolution stands.
				return 1 === count( $listed ) && $listed[0]->names_locality( $city ) && $this->saved_region_agrees_with( $listed[0] ) ? '' : $city;
			}

			if ( 1 === count( $listed ) ) {
				return '';
			}

			return $this->names_listed_settlement( $city, $country ) ? $city : '';
		}

		/**
		 * Whether the customer's saved region ({@see self::customer_saved_region_name()}) is the
		 * region of `$place` — `true` when no region is saved. Compared by the folded name, then
		 * without type words, like {@see self::record_state_code()}; the settlement's own name stands
		 * in for a record without a region (a city of federal significance).
		 *
		 * @since 2.0.26
		 *
		 * @param Location_Record $place A listed place.
		 *
		 * @return bool
		 */
		private function saved_region_agrees_with( Location_Record $place ): bool {
			$saved = $this->customer_saved_region_name();

			if ( '' === trim( $saved ) ) {
				return true;
			}

			$component = $place->region();
			$name      = null !== $component ? trim( (string) $component['name'] ) : '';

			if ( '' === $name ) {
				$component = $place->settlement();
				$name      = null !== $component ? trim( (string) $component['name'] ) : '';
			}

			foreach ( [ false, true ] as $drop_type_words ) {
				$wanted = self::fold_region_name( $name, $drop_type_words );

				if ( '' !== $wanted && self::fold_region_name( $saved, $drop_type_words ) === $wanted ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Resolves the `fixed` default-locality policy (spec §4.6/D15
		 * amendment): the merchant's stored record is served AS-IS when the
		 * D15 chain still resolves the SAME provider for its level — meaning
		 * its `provider_id` namespace is still valid — otherwise it is
		 * STRANDED (the store switched providers since it was picked) and is
		 * re-resolved by components through whichever provider the chain now
		 * resolves for that level ({@see self::reresolve_fixed_default()}). It writes no
		 * store setting and caches the outcome in a five-minute transient (#1624).
		 *
		 * PURE READ, no store-settings write (review finding F2): this method
		 * is reached from {@see self::get_customer_record()}'s lazy trigger,
		 * which the public, unauthenticated `/location/suggest` route reaches
		 * for every anonymous guest — a customer-facing getter must never
		 * mutate the merchant's `default_locality_record` /
		 * `default_locality_needs_repick` store settings, or an anonymous
		 * visitor's search-box keystrokes could silently re-point the
		 * merchant's configured default to whatever a re-resolution happens to
		 * match. Earlier revisions REPLACED the stored record here so only the
		 * first customer after a provider switch paid the re-resolution cost;
		 * that "optimization" WAS the vulnerability, so it is gone. Each
		 * stranded lookup outcome is instead cached for five minutes without
		 * changing the merchant setting; a found record still travels through
		 * THAT customer's session/account via the caller. Persisting a re-resolved
		 * record onto the merchant's own setting (so later customers skip the
		 * re-computation too) belongs in an authenticated admin action or a
		 * scheduled resync — neither exists yet in this codebase; the settings
		 * page instead surfaces the stranded state live (never from a stored
		 * flag this method would have to keep honest) — see
		 * {@see Location_Provider_Registry::apply_default_locality_status_note()}.
		 *
		 * A failed re-resolution (nothing to re-resolve THROUGH, an ambiguous
		 * or absent match, or the new provider's `suggest()` throwing) treats
		 * the default as unset for this call — a stale foreign-namespace
		 * record is never served either way.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 No longer writes {@see Location_Provider_Registry::set_default_locality_record()}
		 *              / the (issue #406: since removed) needs-repick setter
		 *              — review finding F2: a customer-facing getter must not
		 *              mutate store settings.
		 *
		 * @return Location_Record|null
		 */
		private function resolve_fixed_default(): ?Location_Record {
			$stored = $this->registry->get_default_locality_record();

			if ( null === $stored ) {
				return null;
			}

			// The record's OWN country, not the country-blind walk (#353). Every record
			// carries a required, non-empty ISO-3166 alpha-2 `country`
			// ({@see Location_Record::from_array()}), and the sibling path over the same
			// kind of object — {@see self::is_customer_record_stale()} — has always passed
			// it. Walking blind here asked "does anyone serve this LEVEL anywhere", which
			// can answer with a provider that does not cover the record's country at all;
			// the fixed default was then measured as current against a provider that could
			// never resolve it.
			return $this->reresolve_stranded_record( $stored );
		}

		/**
		 * Gives back `$stored` as it is when the D15 chain still resolves the provider it names, otherwise
		 * re-resolves it THROUGH the provider the chain resolves now (by name, unambiguous match only — see
		 * {@see self::reresolve_fixed_default()}). The one routine behind the `fixed` default and behind every
		 * other record a merchant stored, e.g. the cities of a method's city limit.
		 *
		 * Writes no store setting. Caches the stranded lookup outcome in a five-minute transient (#1624);
		 * the caller decides what to keep.
		 *
		 * `$across_providers` is the city limit's wider matching (#1185): a settlement is also accepted by bare name +
		 * region, and the bare name is asked as a second query. The `fixed` default keeps the exact-label rule.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 `$across_providers` (#1185).
		 *
		 * @param Location_Record $stored           A record a merchant stored earlier.
		 * @param bool            $across_providers Whether to match by name + region across providers' label formats.
		 *
		 * @return Location_Record|null The record to use now, or `null` when no provider serves its level or
		 *                              the name does not match exactly one place.
		 */
		public function reresolve_stranded_record( Location_Record $stored, bool $across_providers = false ): ?Location_Record {
			$current_provider = $this->provider_for_level( $stored->level(), $stored->country() );

			if ( null !== $current_provider && $current_provider->get_id() === $stored->provider_id() ) {
				return $stored;
			}

			if ( null === $current_provider ) {
				return null;
			}

			$cache_key = 'woodev_location_stranded_' . hash( 'sha256', $stored->key() . '|' . $current_provider->get_id() . '|' . ( $across_providers ? 'wide' : 'exact' ) );
			$cached    = get_transient( $cache_key );

			if ( is_array( $cached ) && array_key_exists( 'record', $cached ) ) {
				if ( null === $cached['record'] ) {
					return null;
				}

				if ( is_array( $cached['record'] ) ) {
					try {
						return Location_Record::from_array( $cached['record'] );
					} catch ( \InvalidArgumentException $exception ) {
						// Ignore an entry written by an older or incompatible record schema.
					}
				}
			}

			$result = $this->reresolve_fixed_default( $current_provider, $stored, $across_providers );
			// Five minutes suppresses repeated page-load lookups without making a provider outage or changed directory sticky.
			set_transient( $cache_key, [ 'record' => null !== $result ? $result->to_array() : null ], 5 * 60 );

			return $result;
		}

		/**
		 * Re-resolves a stranded `fixed` default THROUGH `$provider` — the D15
		 * chain's current answer for `$stored`'s own level, which is by
		 * construction NOT the provider `$stored->provider_id()` names
		 * (that is exactly what makes it stranded, see
		 * {@see self::resolve_fixed_default()}). Queries `$provider->suggest()`
		 * with `$stored`'s own label (or, failing that, its own level's
		 * component name) scoped to `$stored`'s parent components, and accepts
		 * only an UNAMBIGUOUS match (review finding F2b) — see
		 * {@see self::matching_candidates()}. Never throws: a provider failure,
		 * an empty/refused query, an unnarrowable scope, or no unambiguous
		 * match at all, all resolve to `null`.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Refuses a settlement/address-level record with no
		 *              parent component to narrow by, rather than silently
		 *              issuing a country-wide search (review finding F2:
		 *              DaData's own constraint builder reads only `region`/
		 *              `settlement` names, so an empty components array yields
		 *              no `locations` filter at all).
		 * @since 2.0.2 Requires {@see self::matching_candidates()} instead of
		 *              blindly accepting `$records[0]` (review finding F2b).
		 * @since 2.0.2 `$across_providers` (#1185): the city limit matches a settlement by bare name + region when
		 *              the display label differs, and retries with the bare name when the label finds nothing
		 *              (another provider formats labels its own way). Off, the behaviour is the `fixed` default's
		 *              original: one query, exact label.
		 *
		 * @param Location_Provider $provider         The provider to re-resolve through.
		 * @param Location_Record   $stored           The stranded stored record.
		 * @param bool              $across_providers Whether to use the city limit's wider matching.
		 *
		 * @return Location_Record|null
		 */
		private function reresolve_fixed_default( Location_Provider $provider, Location_Record $stored, bool $across_providers = false ): ?Location_Record {
			$queries = $across_providers ? self::queries_for( $stored ) : array_values( array_filter( [ self::query_text_for( $stored ) ] ) );

			if ( [] === $queries ) {
				return null;
			}

			if ( self::needs_parent_narrowing( $stored ) && [] === self::parent_components_above( $stored ) ) {
				return null;
			}

			foreach ( $queries as $query ) {
				try {
					// Stamped for THIS provider call: a provider reports its narrowing on the scope, and an unstamped
					// one raises `_doing_it_wrong()` — printed into an AJAX reply when display_errors is on.
					$records = $provider->suggest( $query, self::scope_for_reresolution( $stored )->for_provider( $provider->get_id() ) );
				} catch ( \Throwable $exception ) {
					return null;
				}

				$matches = self::matching_candidates( $records, $stored, $across_providers );

				// Two places answer to the name (homonyms): never guess, and never let a looser query pick one.
				if ( count( $matches ) > 1 ) {
					return null;
				}

				if ( 1 === count( $matches ) ) {
					return $matches[0];
				}
			}

			return null;
		}

		/**
		 * Whether {@see self::reresolve_fixed_default()} must have a non-empty
		 * parent constraint before it may query at all — every level except
		 * `region` (which has no parent to narrow by in the first place; see
		 * {@see self::scope_for_reresolution()}).
		 *
		 * @since 2.0.2
		 *
		 * @param Location_Record $stored The stranded stored record.
		 *
		 * @return bool
		 */
		private static function needs_parent_narrowing( Location_Record $stored ): bool {
			return Location_Record::LEVEL_REGION !== $stored->level();
		}

		/**
		 * The candidates that name the same place as `$stored`: the SAME level and the EXACT SAME display label
		 * (review finding F2b). With `$across_providers` (the city limit, #1185) the rule is wider and stricter at once:
		 *
		 *  - when the stored record has a region, a candidate must have one too and it must agree — for an exact label
		 *    as well (a provider can answer an unqualified same-label settlement of another region);
		 *  - a settlement is also accepted when its bare name equals the stored one in that same region — a display
		 *    label is formatted by the provider that produced it («г Пушкин» / «Пушкин, Санкт-Петербург»), the
		 *    settlement and region names are what providers share.
		 *
		 * A stored record without a region keeps the label rule alone.
		 *
		 * The caller accepts a result only when it is the ONE candidate: zero or several (two same-named settlements —
		 * the «Мирный» scenario the review measured against DaData) refuse rather than guess; `$records[0]` was never a
		 * safe proxy for «the merchant's own locality».
		 *
		 * @since 2.0.2
		 *
		 * @param Location_Record[] $records           Candidates `$provider->suggest()` returned.
		 * @param Location_Record   $stored            The stored record being replaced.
		 * @param bool              $across_providers Whether to apply the city limit's rule.
		 *
		 * @return Location_Record[]
		 */
		private static function matching_candidates( array $records, Location_Record $stored, bool $across_providers = false ): array {
			if ( ! $across_providers ) {
				return array_values(
					array_filter(
						$records,
						static fn( $candidate ): bool => $candidate instanceof Location_Record
							&& $candidate->level() === $stored->level()
							&& $candidate->label() === $stored->label()
					)
				);
			}

			$stored_region    = $stored->region();
			$stored_settle    = $stored->settlement();
			$by_name          = Location_Record::LEVEL_SETTLEMENT === $stored->level() && null !== $stored_settle;
			$stored_region_nm = null !== $stored_region ? Location_Record::normalize_region_name( (string) $stored_region['name'] ) : '';
			$stored_city_nm   = null !== $stored_settle ? Location_Record::normalize_city_name( (string) $stored_settle['name'], (string) ( $stored_settle['type'] ?? '' ) ) : '';

			return array_values(
				array_filter(
					$records,
					static function ( $candidate ) use ( $stored, $stored_region, $by_name, $stored_region_nm, $stored_city_nm ): bool {
						if ( ! $candidate instanceof Location_Record || $candidate->level() !== $stored->level() ) {
							return false;
						}

						if ( null !== $stored_region ) {
							$region = $candidate->region();

							if ( null === $region || Location_Record::normalize_region_name( (string) $region['name'] ) !== $stored_region_nm ) {
								return false;
							}
						}

						if ( $candidate->label() === $stored->label() ) {
							return true;
						}

						$settlement = $candidate->settlement();

						return $by_name
							&& null !== $stored_region
							&& null !== $settlement
							&& '' !== $stored_city_nm
							&& Location_Record::normalize_city_name( (string) $settlement['name'], (string) ( $settlement['type'] ?? '' ) ) === $stored_city_nm;
					}
				)
			);
		}

		/**
		 * The free-text queries {@see self::reresolve_fixed_default()} asks the new provider, in order: the stored
		 * display label ({@see self::query_text_for()}) and — for a settlement — its bare name, which another
		 * provider's search understands even when it does not parse the first provider's label formatting.
		 *
		 * @since 2.0.2
		 *
		 * @param Location_Record $stored The stored record.
		 *
		 * @return string[] Distinct, non-empty; `[]` when there is nothing to search by.
		 */
		private static function queries_for( Location_Record $stored ): array {
			$queries    = [ self::query_text_for( $stored ) ];
			$settlement = Location_Record::LEVEL_SETTLEMENT === $stored->level() ? $stored->settlement() : null;

			if ( null !== $settlement ) {
				$queries[] = trim( (string) $settlement['name'] );
			}

			return array_values( array_unique( array_filter( $queries, static fn( string $query ): bool => '' !== $query ) ) );
		}

		/**
		 * Builds the lookup scope {@see self::reresolve_fixed_default()} queries
		 * `$stored`'s replacement through — the country/level pair plus,
		 * for a settlement/address-level record, the components ABOVE its own
		 * level (`Location_Scope::within_components()`, built specifically for
		 * this "have components, no record from THIS provider yet" case — see
		 * that method's own docblock). A region-level record has no parent to
		 * constrain by, so it scopes by country alone.
		 *
		 * @since 2.0.2
		 *
		 * @param Location_Record $stored The stranded stored record.
		 *
		 * @return Location_Scope
		 */
		private static function scope_for_reresolution( Location_Record $stored ): Location_Scope {
			if ( Location_Record::LEVEL_REGION === $stored->level() ) {
				return Location_Scope::for_country( $stored->country(), $stored->level() );
			}

			return Location_Scope::within_components( $stored->country(), $stored->level(), self::parent_components_above( $stored ) );
		}

		/**
		 * Extracts the component groups ABOVE `$record`'s own level — region
		 * (+district) for a settlement-level record, region/district/settlement
		 * for an address-level one — in the shape
		 * {@see Location_Scope::within_components()} expects. A region-level
		 * record has nothing above it, so this returns `[]` for one (never
		 * called for that level anyway — see {@see self::scope_for_reresolution()}).
		 *
		 * @since 2.0.2
		 *
		 * @param Location_Record $record The record to extract parent components from.
		 *
		 * @return array<string, mixed>
		 */
		private static function parent_components_above( Location_Record $record ): array {
			$components = [];

			if ( Location_Record::LEVEL_REGION === $record->level() ) {
				return $components;
			}

			if ( null !== $record->region() ) {
				$components['region'] = $record->region();
			}

			if ( null !== $record->district() ) {
				$components['district'] = $record->district();
			}

			if ( Location_Record::LEVEL_ADDRESS === $record->level() && null !== $record->settlement() ) {
				$components['settlement'] = $record->settlement();
			}

			return $components;
		}

		/**
		 * The free-text query {@see self::reresolve_fixed_default()} searches
		 * the new provider with: `$record`'s own display label when it has
		 * one, otherwise the name of its own level's component group
		 * (region/settlement/street), otherwise `''` — an empty query is the
		 * caller's signal to give up rather than issue a call no provider
		 * could usefully answer.
		 *
		 * @since 2.0.2
		 *
		 * @param Location_Record $record The record to derive a query from.
		 *
		 * @return string
		 */
		private static function query_text_for( Location_Record $record ): string {
			if ( '' !== $record->label() ) {
				return $record->label();
			}

			switch ( $record->level() ) {
				case Location_Record::LEVEL_REGION:
					$component = $record->region();
					break;

				case Location_Record::LEVEL_SETTLEMENT:
					$component = $record->settlement();
					break;

				default:
					$component = $record->street();
					break;
			}

			return null !== $component ? (string) $component['name'] : '';
		}

		/**
		 * Resolves the `geoip` default-locality policy (spec D11): the
		 * customer's own IP (`WC_Geolocation::get_ip_address()`, mirroring the
		 * trusted-IP discipline {@see \Woodev\Framework\Shipping\Rest_Api\Location_Controller}'s
		 * own rate-limit trait already uses) run through {@see self::locate()}.
		 * An unresolvable IP resolves to `null` the same way every other
		 * `locate()` miss does — see that method's own docblock.
		 *
		 * A located record whose own {@see Location_Record::country()} disagrees
		 * with {@see self::customer_shipping_country()} is refused (#587): `null`,
		 * deliberately. `customer_shipping_country()` — the LIVE WooCommerce
		 * customer's shipping country when one is set, falling back to
		 * {@see self::resolve_default_country()}'s store-setting/`RU` floor only
		 * when it is not — is the SAME authority {@see self::is_customer_record_stale()}
		 * rule (b) already checks a record's country against. This is deliberately
		 * NOT `resolve_default_country()` alone: that method is only the
		 * checkout-field-less store-wide floor, and its own docblock is explicit
		 * that the live field is each CALLER's job, never that method's — it is
		 * not itself an authority on where the customer currently is.
		 *
		 * This is not a new rule this method invents: this method's direct caller
		 * is {@see self::resolve_default()} — `public` and callable on its own;
		 * {@see self::get_customer_record()} reaches this method only indirectly,
		 * through that call, and already runs every freshly-resolved default —
		 * BEFORE it is ever persisted or served — through
		 * {@see self::is_customer_record_stale()}'s same rule (b) (that gate's own
		 * FIX 1, adversarial review finding, s78). A located record whose country
		 * disagreed with `customer_shipping_country()` was therefore already
		 * refused before this change; this method now states that ONE rule
		 * explicitly, at the point the record is produced, instead of leaving it
		 * implicit inside a gate that also independently checks provider
		 * ownership (rule (a), unrelated to country).
		 *
		 * This does NOT close the underlying report in full: when WooCommerce's
		 * own `woocommerce_default_customer_address` setting is `base` (WooCommerce
		 * never geolocates the live customer), `customer_shipping_country()` falls
		 * straight through to `resolve_default_country()` — the store's own base
		 * country — so a foreign visitor's geoip record is refused there too, and
		 * the merchant still gets no record and no signal. That remainder is the
		 * deliberate scope of variant A (operator decision, 27.08.2026, #587): the
		 * country-resolution chain itself stays untouched; only the refusal the
		 * existing rule already produced is now stated where it happens, instead
		 * of merely being an effect of a gate reached one call away.
		 *
		 * {@see self::FILTER_GEOIP_COUNTRY_MISMATCH} makes this specific refusal
		 * observable/overridable.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 States explicitly, at the point a geoip record is produced,
		 *              the country refusal {@see self::get_customer_record()}
		 *              already applied via {@see self::is_customer_record_stale()}
		 *              rule (b) (#587) — filterable via
		 *              {@see self::FILTER_GEOIP_COUNTRY_MISMATCH}.
		 *
		 * @return Location_Record|null
		 */
		private function resolve_geoip_default(): ?Location_Record {
			if ( ! class_exists( '\\WC_Geolocation' ) ) {
				return null;
			}

			$ip = (string) \WC_Geolocation::get_ip_address();

			if ( '' === $ip ) {
				return null;
			}

			$record = $this->locate( $ip );

			if ( null === $record ) {
				return null;
			}

			$country = $this->customer_shipping_country();

			if ( $record->country() !== $country ) {
				/**
				 * Filters the result of this reconciliation step for a
				 * geoip-located record whose own country disagreed with
				 * {@see self::customer_shipping_country()} (#587) — see
				 * {@see self::FILTER_GEOIP_COUNTRY_MISMATCH} for the full
				 * rationale. Purely a diagnostic/override seam: nothing in
				 * this codebase consumes it yet.
				 *
				 * The return is validated: only a {@see Location_Record}
				 * instance or `null` is accepted. Anything else a hooked
				 * callback returns — `false`, a string, an array, an
				 * unrelated object — degrades to `null`: the refusal stands,
				 * silently and safely, instead of being passed through to a
				 * caller typed `?Location_Record`.
				 *
				 * @since 2.0.2
				 * @since 2.0.2 The return is now validated; an unusable value
				 *              degrades to the refusal instead of propagating
				 *              (#587).
				 *
				 * @param Location_Record|null $resolved The chain's own answer —
				 *                                        always `null`.
				 * @param Location_Record      $record   The refused record,
				 *                                        unmodified.
				 * @param string                $country  The country of authority
				 *                                        the record's own country
				 *                                        was compared against.
				 */
				$filtered = apply_filters( self::FILTER_GEOIP_COUNTRY_MISMATCH, null, $record, $country );

				return $filtered instanceof Location_Record ? $filtered : null;
			}

			return $record;
		}

		/**
		 * Resolves a geo-IP lookup through the active provider's `locate()`
		 * capability, when it declares one. Shared by {@see self::resolve_geoip_default()}
		 * (the `geoip` default-locality policy) and the admin-only
		 * default-locality picker's own "locate" action
		 * ({@see \Woodev\Framework\Shipping\Rest_Api\Location_Controller::handle_admin_locate_request()}) —
		 * both need the exact same "does the active provider even support
		 * this, and if so what does it say for this IP" answer.
		 *
		 * No `locate` capability ({@see self::supports_locate()}), a
		 * `locate()` miss (`null`), or a thrown failure all resolve to `null`
		 * alike — geo-IP is a legitimate, non-exceptional "no answer" outcome
		 * (see {@see Location_Provider::locate()}'s own docblock), never
		 * cached as a failure by this method (a caller that wants
		 * retry-avoidance implements its own, as {@see self::resolve_geoip_default()}'s
		 * own docblock notes none is needed for that call site).
		 *
		 * @since 2.0.2
		 *
		 * @param string $ip IPv4 or IPv6 address.
		 *
		 * @return Location_Record|null
		 */
		public function locate( string $ip ): ?Location_Record {
			if ( ! $this->supports_locate() ) {
				return null;
			}

			try {
				return $this->registry->get_active_provider()->locate( $ip );
			} catch ( \Throwable $exception ) {
				return null;
			}
		}

		/**
		 * Whether the active provider currently declares the `locate`
		 * capability — the same "is there anything to even ask" check
		 * {@see self::locate()} makes internally, exposed separately so a
		 * caller (the admin-only `/default-locality/locate` route) can tell
		 * "this capability does not exist right now" (a 404-worthy, "this
		 * stopped being true" condition) apart from "it exists but this
		 * particular IP resolved to nothing" (a legitimate 200 + null).
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		public function supports_locate(): bool {
			$provider = $this->registry->get_active_provider();

			return null !== $provider && in_array( Location_Provider::CAPABILITY_LOCATE, $provider->get_capabilities(), true );
		}

		/**
		 * Resolves `$plugin`'s carrier identity for a location record — cached
		 * (Task 5, spec D9).
		 *
		 * `$record` defaults to `null`, which resolves for the customer's
		 * CURRENT record, exactly as before this parameter existed — every
		 * pre-existing caller is unaffected. Pass an explicit `$record` to
		 * resolve for a DIFFERENT record the caller has already chosen to
		 * address by (issue #336: {@see \Woodev\Framework\Shipping\Pickup\Pickup_Handler::location_context()}
		 * passes the settlement-preferred record
		 * {@see \Woodev\Framework\Shipping\Pickup\Pickup_Handler::current_location_record()}
		 * resolved, so the adapter resolves the carrier city for the SAME
		 * record the pickup map is addressed by, not a re-derived current one).
		 *
		 * Returns `null` in two situations a caller cannot tell apart from the
		 * return value alone: `$record` is `null` (explicit or defaulted) and
		 * the customer has no CURRENT record at all yet (this method never even
		 * reaches the cache/adapter in that case — see
		 * {@see self::get_customer_record()} first if the distinction
		 * matters), or the carrier genuinely does not serve the given
		 * locality (a legitimate, cached answer from
		 * {@see Location_Resolution_Cache::resolve_for()} itself).
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Added the optional `$record` parameter (issue #336). The
		 *              default (`null`) is unchanged — do NOT flip it; this
		 *              method has other callers that must keep resolving
		 *              against the customer's current record.
		 *
		 * @param \Woodev\Framework\Shipping\Shipping_Plugin $plugin The plugin
		 *        whose adapter should resolve the given locality.
		 * @param Location_Record|null                       $record The record
		 *        to resolve for. `null` (default) resolves for the customer's
		 *        current record.
		 *
		 * @return mixed|null The plugin's carrier identity (opaque to the
		 *                     framework), or `null` (no record yet, or the
		 *                     carrier does not serve this locality).
		 *
		 * @throws \Throwable Re-thrown, after logging, when the adapter itself
		 *                     threw — see {@see Location_Resolution_Cache::resolve_for()}.
		 */
		public function resolve_for( \Woodev\Framework\Shipping\Shipping_Plugin $plugin, ?Location_Record $record = null ) {
			if ( null === $record ) {
				$current = $this->get_customer_record();

				if ( null === $current ) {
					return null;
				}

				$record = $current['record'];
			}

			return $this->resolution_cache->resolve_for( $plugin, $record );
		}

		/**
		 * Resolves the store-wide fallback country for a checkout that has NO country field at
		 * all (issue #296) — steps 2+3 of the chain `checkout field -> WooCommerce store setting
		 * -> RU`; step 1 (the live checkout field itself) is read by each CALLER, never here:
		 * {@see \Woodev\Framework\Shipping\Rest_Api\Location_Controller::perform_suggest()} reads
		 * the request's own `country` param first and only reaches this method when that is
		 * empty, and `location-cascade.js`'s own `countryFor()` reads the live DOM field first
		 * and only falls back to the `defaultCountry` this method feeds into
		 * {@see \Woodev\Framework\Shipping\Checkout\Checkout_Config::build_location_block()}.
		 * BOTH call sites resolve through this ONE method for the ONE reason this project has
		 * already paid for once: a seam where each side of a client/server boundary shipped its
		 * own, independently-green implementation that quietly disagreed.
		 *
		 * Step 2 reads {@see wc_get_base_location()} — WooCommerce's OWN accessor for "the
		 * store's base country/state", NOT a raw `get_option( 'woocommerce_default_country' )`
		 * read (PR #320 review, finding 3): `wc_get_base_location()` runs the store's location
		 * through `apply_filters( 'woocommerce_get_base_location', ... )` first, which a
		 * multi-store, multi-vendor, or geo plugin may hook to answer something other than the
		 * literal option value — bypassing it made this façade's idea of "the store's base
		 * country" quietly diverge from WooCommerce's own. This is a PLAIN function, not the
		 * `WC()` singleton accessor: the earlier justification for reading `get_option()` directly
		 * ("a `WC()`-mediated call would poison Brain Monkey's function table", see
		 * `Checkout_Config::wc_states()`'s own docblock for that measured cost) conflated the two
		 * — `wc_get_base_location()` is exactly as stubbable per-test as `get_option()` itself
		 * (`Brain\Monkey\Functions\when( 'wc_get_base_location' )`, the same convention already
		 * used elsewhere in this codebase, e.g.
		 * {@see \Woodev\Framework\Shipping\Shipping_Plugin::add_countries_admin_notices()}'s own
		 * `wc_get_base_location()['country'] ?? ''` read), and calling it poisons nothing.
		 * `wc_get_base_location()` already splits WooCommerce's `COUNTRY:STATE` option format
		 * (e.g. `RU:*` for a merchant who picked a country without naming a state) into
		 * `['country' => ..., 'state' => ...]` — a raw, un-split read would treat the literal
		 * string `'RU:*'` as the country code, which is not a well-formed ISO-3166 alpha-2 code
		 * and is exactly the class of mistake that once leaked WooCommerce's `*` "no state"
		 * sentinel to a customer's «Регион» field (gotcha this project has already paid for on the
		 * STATE half of this same option) — {@see self::parse_country_component()} validates the
		 * country component regardless.
		 *
		 * Step 3 (the filter) now runs on the FINAL resolved value on EVERY call, not only when
		 * step 2 yields nothing usable (PR #320 review, finding 2 — the WordPress convention, and
		 * the only reading under which the filter is an actual escape hatch): on a real
		 * WooCommerce install `woocommerce_default_country` is never unset or malformed —
		 * `WC_Install::create_options()` `add_option()`s the General-settings default (`'US:CA'`)
		 * on activation, and the settings page's own country dropdown cannot emit anything else —
		 * so a filter gated on "step 2 answered nothing" could NEVER fire on a real store, and this
		 * project's own worked example ("a Kazakhstan store hooks this to return `KZ`") was
		 * unreachable: a Kazakhstan store's `woocommerce_default_country` already resolves to `KZ`
		 * via step 2, leaving the filter nothing to add. Running it on the final value instead lets
		 * a plugin override the STORE'S OWN base country too, not merely stand in for a missing
		 * one — the only way this filter is ever consulted on a real install. Its own result is
		 * re-validated exactly like step 2's; a non-string return degrades silently rather than
		 * ever being cast (PR #320 review, finding 5 — `(string) $object` on a misbehaving filter's
		 * return would fatal the checkout render, not "degrade to the hard RU default" as promised),
		 * and a string that fails validation (or an unset filter, the default) leaves the
		 * already-resolved value untouched.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Reads {@see wc_get_base_location()} instead of a raw `get_option()` call,
		 *              and applies {@see self::FILTER_DEFAULT_COUNTRY} to the FINAL resolved value
		 *              on every call rather than only when the store setting is unusable (PR #320
		 *              review, findings 2 and 3).
		 *
		 * @return string Upper-cased ISO-3166 alpha-2 country code — never empty, never malformed.
		 */
		public function resolve_default_country(): string {
			$resolved = self::parse_country_component( self::base_location_country() );

			if ( '' === $resolved ) {
				$resolved = 'RU';
			}

			/**
			 * Filters the FINAL resolved fallback country for the checkout-field ->
			 * WooCommerce-store-setting -> `RU` chain (issue #296) — see this method's own
			 * docblock (PR #320 review, finding 2) for why this runs on EVERY resolution, not
			 * only when the store's own base location is unusable.
			 *
			 * @since 2.0.2
			 *
			 * @param string $resolved The chain's own answer before this filter runs — the
			 *                         store's base-location country, or `'RU'` when that is
			 *                         unusable.
			 */
			$filtered = apply_filters( self::FILTER_DEFAULT_COUNTRY, $resolved );

			if ( is_string( $filtered ) ) {
				$parsed = self::parse_country_component( $filtered );

				if ( '' !== $parsed ) {
					return $parsed;
				}
			}

			return $resolved;
		}

		/**
		 * The store's own base-location country, straight from
		 * {@see wc_get_base_location()} — see {@see self::resolve_default_country()}'s own
		 * docblock for why this reads WooCommerce's accessor rather than the raw option.
		 *
		 * @since 2.0.2
		 *
		 * @return string Raw country component, possibly empty or malformed — validated by the
		 *                 caller via {@see self::parse_country_component()}.
		 */
		private static function base_location_country(): string {
			$location = wc_get_base_location();

			return is_array( $location ) ? (string) ( $location['country'] ?? '' ) : '';
		}

		/**
		 * Splits WooCommerce's `COUNTRY:STATE` option format (e.g. `'RU:*'`) and validates the
		 * country component alone — see {@see self::resolve_default_country()}'s own docblock for
		 * why a bare, un-split read is exactly the mistake this method exists to prevent.
		 *
		 * @since 2.0.2
		 *
		 * @param string $raw Raw option/filter value, possibly `COUNTRY:STATE`, possibly malformed.
		 *
		 * @return string Upper-cased 2-letter country code, or `''` when malformed/absent.
		 */
		private static function parse_country_component( string $raw ): string {
			$country = strtoupper( trim( explode( ':', $raw, 2 )[0] ) );

			return 1 === preg_match( '/^[A-Z]{2}$/', $country ) ? $country : '';
		}

		/**
		 * Whether a provider covers `$country` (spec D2: a STATIC,
		 * PHP-answerable list — see {@see Location_Provider::get_countries()}
		 * — so this needs no network call and can arbitrate server-side).
		 *
		 * `$level` decides WHICH provider is consulted (D15 gate fix, block
		 * PR-B). Omitted (or `null`): asks about the ACTIVE provider alone —
		 * the original, still-supported contract. Given a level: delegates to
		 * {@see self::provider_for_level()}'s own joint country+level check
		 * (D15 amendment follow-up: per-country suggest levels) — a country a
		 * provider statically lists but does not actually serve `$level` FOR
		 * (e.g. DaData + `address` in a GeoNames-tier country) is correctly
		 * reported unsupported, not just "no provider resolves the level at
		 * all" as before that check existed.
		 *
		 * Degrades to `false` — never throws — for every unanswerable case: no
		 * provider resolves for the given (or active) selector, or a
		 * `$country` that is not a well-formed ISO-3166 alpha-2 code once
		 * normalized the SAME way {@see Location_Record::from_array()} and
		 * {@see Location_Scope} themselves normalize a country (trim +
		 * upper-case; see their own `/^[A-Z]{2}$/` validation). Unlike those
		 * two constructors, this is a read-side predicate a caller (REST, the
		 * checkout config block) may hand raw, possibly-malformed request
		 * input to, so it answers safely rather than rejecting like they do.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Added the optional `$level` parameter (D15 gate fix,
		 *              block PR-B): the country check must consult whichever
		 *              provider actually serves the requested level, not the
		 *              active provider unconditionally.
		 * @since 2.0.2 The `$level`-given branch now also consults the
		 *              resolved provider's PER-COUNTRY suggest levels (D15
		 *              amendment follow-up), not merely its static country
		 *              list.
		 *
		 * @param string      $country Country code, any case/whitespace.
		 * @param string|null $level   One of {@see Location_Record::LEVELS},
		 *                             or `null` to ask about the active
		 *                             provider alone.
		 *
		 * @return bool
		 *
		 * @throws \InvalidArgumentException When `$level` is given and is not
		 *                                    one of {@see Location_Record::LEVELS}
		 *                                    — see {@see self::provider_for_level()}.
		 */
		public function is_country_supported( string $country, ?string $level = null ): bool {
			if ( null !== $level ) {
				return null !== $this->provider_for_level( $level, $country );
			}

			$provider = $this->registry->get_active_provider();

			if ( null === $provider ) {
				return false;
			}

			$normalized = strtoupper( trim( $country ) );

			if ( 1 !== preg_match( '/^[A-Z]{2}$/', $normalized ) ) {
				return false;
			}

			return in_array( $normalized, $provider->get_countries(), true );
		}

		/**
		 * The union, across the WHOLE D15 provider chain, of every country ANY
		 * resolved provider covers at ANY level (D15 gate fix, block PR-B).
		 *
		 * Walks {@see Location_Record::LEVELS}, resolving each level's
		 * provider via {@see self::provider_for_level()} and collecting
		 * {@see Location_Provider::get_countries()} — deduplicated by provider
		 * id, so a provider serving more than one level (the common case: the
		 * bundled DaData fallback serves all three) is only ever asked once.
		 * This is the set the checkout config's `location.countries` block
		 * needs: "can the layer do something for this country AT ALL", not
		 * "does the active provider alone cover it" — a country only a
		 * FALLBACK serves at one level must still surface here.
		 *
		 * Normalized the same way {@see self::is_country_supported()}
		 * normalizes a single country (trim + upper-case), so a caller
		 * intersecting this against its own list never has to renormalize
		 * either side.
		 *
		 * @since 2.0.2
		 *
		 * @return string[] Normalized (upper-case) ISO-3166 alpha-2 codes,
		 *                  deduplicated, in no particular order.
		 */
		public function get_supported_countries(): array {
			$seen_provider_ids = [];
			$countries         = [];

			foreach ( Location_Record::LEVELS as $level ) {
				$provider = $this->provider_for_level( $level );

				if ( null === $provider || isset( $seen_provider_ids[ $provider->get_id() ] ) ) {
					continue;
				}

				$seen_provider_ids[ $provider->get_id() ] = true;

				foreach ( $provider->get_countries() as $code ) {
					$countries[ strtoupper( trim( (string) $code ) ) ] = true;
				}
			}

			return array_keys( $countries );
		}

		/**
		 * Which suggest LEVELS the D15 chain resolves for ONE specific country
		 * — `region`/`settlement`/`address` => whether SOME configured
		 * provider serves that level FOR THIS COUNTRY (D15 amendment
		 * follow-up: per-country suggest levels).
		 *
		 * This is the per-country twin of the country-blind question a single
		 * flat `levels` map could once answer: DaData genuinely serves
		 * `address` in RU/BY/KZ/UZ but not in AM/AZ/KG/TJ/TM, so "does some
		 * provider serve `address`" no longer has one true/false answer across
		 * every country the layer covers — it depends on which country the
		 * customer is currently addressing. {@see Checkout_Config} calls this
		 * once per country in its own `countries` list to build a per-country
		 * `levels` map, rather than the framework guessing which single
		 * country's answer the client will need next — the client cannot
		 * refresh the config on a plain country-field change (no round-trip in
		 * that path today), so the config ships the WHOLE map up front.
		 *
		 * Never reveals WHICH provider serves a level (spec D15) — this reads
		 * only {@see self::provider_for_level()}'s null/non-null answer, never
		 * the resolved instance's own id.
		 *
		 * @since 2.0.2
		 *
		 * @param string $country ISO-3166 alpha-2 country code, any case/whitespace.
		 *
		 * @return array{region: bool, settlement: bool, address: bool}
		 */
		public function get_levels_for_country( string $country ): array {
			$levels = [];

			foreach ( Location_Record::LEVELS as $level ) {
				$levels[ $level ] = null !== $this->provider_for_level( $level, $country );
			}

			return $levels;
		}

		/**
		 * Whether the locality CHOOSER can actually operate for one suggest level in
		 * one country — the single predicate every server-side check that demands a
		 * chooser pick must ask before it demands one.
		 *
		 * The chooser reaches the buyer only when {@see Checkout_Config::build()} /
		 * {@see Checkout_Config::build_location_config()} emit the `location` block,
		 * which they do only when {@see self::is_active()} holds, and the client then
		 * enables a level only where {@see self::get_levels_for_country()} reports
		 * it (the very same {@see self::provider_for_level()} answer used here). A
		 * stored field mode (`ajax-select2`) says nothing about either: it survives
		 * a removed token or a country the provider does not cover, leaving the
		 * buyer with plain inputs and NO way to select a record. A guard that
		 * keyed on the stored mode alone would then refuse a city nobody can pick —
		 * and, running on every checkout submit, block the whole checkout.
		 *
		 * @since 2.0.2
		 *
		 * @param string      $level   One of {@see Location_Record::LEVELS}.
		 * @param string|null $country ISO-3166 alpha-2 country code, or `null`/`''`
		 *                             for the country-blind answer.
		 *
		 * @return bool
		 *
		 * @throws \InvalidArgumentException When `$level` is not one of
		 *                                    {@see Location_Record::LEVELS}.
		 */
		public function is_level_chooser_available( string $level, ?string $country = null ): bool {
			if ( '' === trim( (string) $country ) ) {
				$country = null;
			}

			return $this->is_active() && null !== $this->provider_for_level( $level, $country );
		}

		/**
		 * Which PROVIDER owns each suggest LEVEL for ONE specific country —
		 * `region`/`settlement`/`address` => the id of the provider the D15
		 * chain resolves for that level in that country, or `''` (never
		 * `null`) when no provider serves it there.
		 *
		 * This is the D15 spec's one deliberate exception (issue #352): the
		 * sibling {@see self::get_levels_for_country()} exists specifically so
		 * the client never learns WHICH provider serves a level, only WHETHER
		 * one does — but nothing NEW leaks by adding this method. The provider
		 * id is ALREADY visible to the client on every persisted record
		 * ({@see Location_Record::to_array()} includes `provider_id`, and
		 * {@see Location_Record::key()} is literally `provider_id:native_id`),
		 * so this method only republishes, ahead of a pick, information the
		 * client already receives the moment it makes one. What genuinely
		 * changes is that the client can now act on ownership BEFORE posting a
		 * record — see below.
		 *
		 * The reason this is needed at all: a store can run a mixed provider
		 * chain, e.g. the active provider serving `region`/`settlement` and
		 * the bundled fallback serving `address`. {@see \Woodev\Framework\Shipping\Location\Customer_Location_Store::rebuild_chain()}
		 * only keeps a shallower stored record when the new one can PROVE
		 * kinship with it ({@see Location_Record::is_within()}, which requires
		 * every ancestor to share the SAME provider — issue #334, deliberately
		 * NOT weakened here: a Moscow settlement must not survive a
		 * Saint-Petersburg address, and cross-provider kinship cannot be
		 * proven in principle). Without knowing which provider owns which
		 * level, the client cannot tell a same-provider pick (safe to enter
		 * the chain) from a foreign one (would silently amputate every
		 * shallower level once posted) — it would have to post first and find
		 * out never. `location-cascade.js`'s `mayEnterChain()` is the
		 * consumer this method exists for.
		 *
		 * @since 2.0.2
		 *
		 * @param string $country ISO-3166 alpha-2 country code, any case/whitespace.
		 *
		 * @return array{region: string, settlement: string, address: string}
		 */
		public function get_level_owners_for_country( string $country ): array {
			$owners = [];

			foreach ( Location_Record::LEVELS as $level ) {
				$provider          = $this->provider_for_level( $level, $country );
				$owners[ $level ] = null !== $provider ? $provider->get_id() : '';
			}

			return $owners;
		}

		/**
		 * Walks the D15 provider chain for one suggest LEVEL: the active
		 * provider first, when it is configured and declares the level in
		 * {@see Location_Provider::get_suggest_levels()}; otherwise the
		 * bundled provider (registered under
		 * {@see Location_Provider_Registry::DEFAULT_PROVIDER_ID}), when it is
		 * ALSO registered, configured, and itself declares the level;
		 * otherwise `null` — that field stays native (spec §4.7).
		 *
		 * The fallback is consulted ONLY when the active provider does not
		 * already answer for this level: when the active provider itself
		 * serves it, the fallback's `is_configured()`/`get_suggest_levels()`
		 * are never even called. This is load-bearing, not an
		 * optimization-only detail: a later task exposes "which levels are
		 * served" to the client without ever revealing WHICH provider serves
		 * them, so the chain must actually behave as a short-circuiting
		 * priority order, not merely report one.
		 *
		 * `$country` (optional, D15 amendment follow-up: per-country suggest
		 * levels, e.g. DaData genuinely serves `address` in RU/BY/KZ/UZ but
		 * not in AM/AZ/KG/TJ/TM): when given, a candidate is eligible ONLY when
		 * it ALSO covers `$country` ({@see Location_Provider::get_countries()})
		 * AND its {@see Location_Provider::get_suggest_levels()} answer FOR
		 * THAT COUNTRY includes `$level`. Omitted (`null`, the default):
		 * behaves EXACTLY as before this parameter was added — no country
		 * check at all, and each candidate's country-blind (unnarrowed)
		 * level set decides eligibility — so every pre-existing call site
		 * (including this method's own 1-argument form) keeps its original
		 * meaning unchanged.
		 *
		 * `address_suggestions` STORE GATE (Task 10; issue #362; design
		 * S3/§4.2/§7): for `$level === LEVEL_ADDRESS`, the chain walk is
		 * skipped entirely — `$resolved` is forced to `null` — when
		 * {@see Location_Provider_Registry::get_address_suggestions_raw()}
		 * answers `false`. Placed BEFORE the chain walk (never after) so
		 * every OTHER method built on top of this one —
		 * {@see self::get_levels_for_country()}, {@see self::get_level_owners_for_country()},
		 * {@see self::is_country_supported()}, the REST `/suggest` route
		 * ({@see \Woodev\Framework\Shipping\Rest_Api\Location_Controller::perform_suggest()})
		 * — agrees automatically, without each having to re-check the switch
		 * itself. The gate reads the RAW stored flag, never the clamped
		 * {@see Location_Provider_Registry::is_address_suggestions_enabled()}
		 * — see that raw reader's own docblock for why consulting the
		 * clamped value here would be circular. The FILTER below still runs
		 * even while the gate is closed (framework rule: never remove an
		 * extension seam) — a plugin hooking {@see self::FILTER_PROVIDER_FOR_LEVEL}
		 * can still swap in a provider of its own for `address`; the store
		 * switch only decides what THIS chain resolves on its own.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Added the optional `$country` parameter.
		 * @since 2.0.2 Added the `address_suggestions` store gate for
		 *              `LEVEL_ADDRESS` (Task 10; issue #362).
		 *
		 * @param string      $level   One of {@see Location_Record::LEVELS}.
		 * @param string|null $country ISO-3166 alpha-2 country code, or `null`
		 *                              for the country-blind chain walk.
		 *
		 * @return Location_Provider|null
		 *
		 * @throws \InvalidArgumentException When `$level` is not one of
		 *                                    {@see Location_Record::LEVELS}.
		 */
		public function provider_for_level( string $level, ?string $country = null ): ?Location_Provider {
			if ( ! in_array( $level, Location_Record::LEVELS, true ) ) {
				throw new \InvalidArgumentException(
					sprintf(
						'Location_Service::provider_for_level(): "level" must be one of %s, got "%s".',
						implode( ', ', Location_Record::LEVELS ),
						$level
					)
				);
			}

			if ( Location_Record::LEVEL_ADDRESS === $level && ! $this->registry->get_address_suggestions_raw() ) {
				$resolved = null;
			} else {
				$resolved = $this->resolve_provider_for_level( $level, $country );
			}

			/**
			 * Filters the D15 chain's resolved provider for one suggest level.
			 *
			 * @since 2.0.2
			 * @since 2.0.2 Added the `$country` argument.
			 *
			 * @param Location_Provider|null $resolved The chain's own answer
			 *                                          (chosen → bundled
			 *                                          fallback → null; forced
			 *                                          `null` for `address`
			 *                                          while the store switch
			 *                                          is off, without ever
			 *                                          walking the chain).
			 * @param string                 $level    The level being resolved.
			 * A return that is neither `null` nor a {@see Location_Provider} is
			 * discarded and the chain's own answer is kept: this method's
			 * `?Location_Provider` return type makes anything else a fatal
			 * `TypeError`, on the `/location/suggest` REST endpoint the checkout
			 * calls. `null` IS accepted — the chain itself answers `null`, so a
			 * guard that refused it would break the documented contract.
			 *
			 * @since 2.0.2 A return that is neither `null` nor a Location_Provider
			 *              is discarded; the chain's own answer is kept.
			 *
			 * @param string|null             $country  The country the chain was
			 *                                          walked for, or `null` for
			 *                                          the country-blind walk.
			 */
			$filtered = apply_filters( self::FILTER_PROVIDER_FOR_LEVEL, $resolved, $level, $country );

			return null === $filtered || $filtered instanceof Location_Provider ? $filtered : $resolved;
		}

		/**
		 * Whether a provider is registered under `$provider_id` — a thin proxy
		 * for {@see Location_Provider_Registry::has_provider()} so a caller
		 * holding only this façade (e.g.
		 * {@see \Woodev\Framework\Shipping\Rest_Api\Location_Controller}) never
		 * needs its own reference to the registry singleton.
		 *
		 * Answers "is this id registered AT ALL", regardless of whether the
		 * provider is configured or serves any particular level/country —
		 * {@see self::provider_by_id()} is the eligibility check built on top
		 * of this one.
		 *
		 * @since 2.0.2
		 *
		 * @param string $provider_id Provider id.
		 *
		 * @return bool
		 */
		public function has_provider( string $provider_id ): bool {
			return $this->registry->has_provider( $provider_id );
		}

		/**
		 * Gets ONE registered provider by its raw id, with NO eligibility gating
		 * (#488 slice 3, D5) — unlike {@see self::provider_by_id()}, which
		 * additionally checks `is_configured()` and per-level/country service.
		 *
		 * The D5 lazy-verification step needs the OPPOSITE of that gating: it must
		 * always attempt `resolve_key()` on the SAME provider that produced a
		 * stored key, so an "unconfigured" or "does not serve this level right
		 * now" condition surfaces as a THROWN, caught, `failed`
		 * {@see Popular_Settlement_Verification} outcome — never a silent skip
		 * that would leave a stale row unverified with nothing logged (spec D6:
		 * "failed" is not "gone", and a provider outage must never block a
		 * purchase, but it must still be OBSERVABLE).
		 *
		 * @since 2.0.2
		 *
		 * @param string $provider_id The provider's own {@see Location_Provider::get_id()}.
		 *
		 * @return Location_Provider|null Null only when no such provider is registered at all.
		 */
		public function get_registered_provider( string $provider_id ): ?Location_Provider {
			return $this->registry->get_providers()[ $provider_id ] ?? null;
		}

		/**
		 * Carrier city ids for a location record — the public, token-free way a
		 * carrier's {@see Location_Adapter} can get the carrier's own city code
		 * for a customer's locality (#1136).
		 *
		 * **SECONDARY, RU-only source — a FALLBACK.** Only the bundled DaData
		 * provider can answer (`POST findById/delivery`), only for Russian
		 * settlements, and DaData scrapes these ids from the carriers, so they can
		 * be STALE. A carrier adapter must resolve through its own carrier lookup
		 * FIRST, use this only when that finds nothing, and verify any id it gets
		 * here against the carrier before trusting it.
		 *
		 * The record must be one DaData produced and DaData must be registered and
		 * configured. Everything else — a record some other provider produced, a
		 * non-RU record, DaData unregistered or without a token, no city/settlement
		 * FIAS id in the record, DaData knowing nothing — answers `[]` (fail
		 * closed, never a throw for "not configured"). The token stays inside the
		 * provider; see {@see Providers\Dadata_Provider::delivery_ids()} for the key
		 * choice, the cache and the shape of the answer.
		 *
		 * @since 2.0.2
		 *
		 * @param Location_Record $record A location record, typically the one
		 *                                {@see self::resolve_for()} hands an adapter.
		 *
		 * @return array<string, string> Carrier ids keyed by DaData's field name
		 *                               (`cdek_id`, `boxberry_id`, …), values as
		 *                               strings. Empty when there is no answer.
		 *
		 * @throws Location_Provider_Exception When the DaData request itself fails —
		 *                                      a transient failure the caller must not
		 *                                      cache as "no answer".
		 */
		public function get_delivery_ids( Location_Record $record ): array {
			if ( Location_Provider_Registry::DEFAULT_PROVIDER_ID !== $record->provider_id() ) {
				return [];
			}

			$provider = $this->get_registered_provider( Location_Provider_Registry::DEFAULT_PROVIDER_ID );

			if ( ! $provider instanceof Providers\Dadata_Provider || ! $provider->is_configured() ) {
				return [];
			}

			return $provider->delivery_ids( $record );
		}

		/**
		 * The same locality a record describes, spelled in `$language` — the public,
		 * token-free way a carrier's {@see Location_Adapter} can get the Russian
		 * spelling (the language a Russian carrier's dictionary is in) of a record a
		 * customer picked in another language (#1152).
		 *
		 * The identity is unchanged — the answer has the same key, FIAS id and
		 * coordinates; only the human text (label, region / settlement names)
		 * differs. A provider's `en` answer is a transliteration, which cannot be
		 * matched against a Cyrillic dictionary; this gets the Cyrillic one instead
		 * of guessing it back.
		 *
		 * **A provider that cannot do it answers `null`**, and a caller MUST be able
		 * to carry on without — fall back to the record it already has. Today only
		 * the bundled DaData provider can answer (`POST findById/address` with an
		 * explicit `language`). `null` is the answer for everything else too: a
		 * record some other provider produced, DaData unregistered or without a
		 * token, a derived key, a language other than `ru` / `en`, DaData knowing
		 * nothing for the id. Never a throw for «not configured» or «unsupported».
		 *
		 * The answer is cached per `(language, id)` — a week for a found record, a
		 * day for «unknown id» — see
		 * {@see Providers\Dadata_Provider::record_in_language()}. The token stays
		 * inside the provider.
		 *
		 * @since 2.0.2
		 *
		 * @param Location_Record $record   A location record, typically the one
		 *                                  {@see self::resolve_for()} hands an adapter.
		 * @param string          $language `ru` (the default) or `en`.
		 *
		 * @return Location_Record|null The record in `$language`, or null when this
		 *                              provider cannot supply it.
		 *
		 * @throws Location_Provider_Exception When the provider's request itself fails — a
		 *                                      transient failure the caller must not cache
		 *                                      as «cannot do it».
		 */
		public function get_record_in_language( Location_Record $record, string $language = 'ru' ): ?Location_Record {
			if ( Location_Provider_Registry::DEFAULT_PROVIDER_ID !== $record->provider_id() ) {
				return null;
			}

			$provider = $this->get_registered_provider( Location_Provider_Registry::DEFAULT_PROVIDER_ID );

			if ( ! $provider instanceof Providers\Dadata_Provider || ! $provider->is_configured() ) {
				return null;
			}

			return $provider->record_in_language( $record, $language );
		}

		/**
		 * Gets the shared {@see Popular_Settlement_Store} instance (#488 slice 3)
		 * — a thin delegate to {@see Location_Provider_Registry::popular_settlement_store()}
		 * so {@see \Woodev\Framework\Shipping\Rest_Api\Location_Controller} (which
		 * only ever holds a {@see self} instance, never the registry directly —
		 * see this façade's own constructor docblock) can reach the SAME store
		 * instance enrolment already writes to.
		 *
		 * @since 2.0.2
		 *
		 * @return Popular_Settlement_Store
		 */
		public function popular_settlement_store(): Popular_Settlement_Store {
			return $this->registry->popular_settlement_store();
		}

		/**
		 * Whether a settlement record a customer's form POSTED (not one a provider just answered) is
		 * safe to persist without asking the provider again (issue #332, the My Account «Save
		 * address» write).
		 *
		 * `POST /location/select` ({@see \Woodev\Framework\Shipping\Rest_Api\Location_Controller::handle_select_request()})
		 * trusts a posted record's shape ({@see Location_Record::from_array()}) and re-checks it
		 * against the provider only when it is a STALE popular-list pick (D5). This is the same
		 * rule for a caller that has no live request to spend on a provider: a record owned by a
		 * provider that is no longer registered, or one whose popular-list row has outlived its
		 * freshness clock, is refused here — the caller falls back to resolving the typed city by
		 * name — instead of verified in-line, so a form save never waits on a provider call.
		 *
		 * @since 2.0.2
		 *
		 * @param Location_Record $record The record the customer's form carried.
		 *
		 * @return bool
		 */
		public function accepts_posted_pick( Location_Record $record ): bool {
			if ( null === $this->get_registered_provider( $record->provider_id() ) ) {
				return false;
			}

			$store = $this->popular_settlement_store();
			$entry = $store->find_entry_by_key( $record->provider_id(), $record->key() );

			return null === $entry || ! $store->is_stale( $entry );
		}

		/**
		 * Gets the active provider's popular-settlements list for ONE country
		 * (issue #530 — #488's customer-facing half: the list existed, but nothing
		 * served it to the checkout), in the same wire shape
		 * {@see \Woodev\Framework\Shipping\Rest_Api\Location_Controller::to_response_records()}
		 * already uses for `/suggest`/`/list`: `{ key, label, level, record }`, `record`
		 * the settlement's own {@see Location_Record::to_array()} untouched — so a pick
		 * seeded from this list posts to `/select` byte-identical to a search pick
		 * (spec D1: "picking from the popular list must be indistinguishable from
		 * picking through search").
		 *
		 * Gated exactly like
		 * {@see \Woodev\Framework\Shipping\Location\Popular_Settlements_Tools}'s own D3
		 * rule: `[]` — never present-and-partial — when there is no active provider, or
		 * it does not declare {@see Location_Provider::CAPABILITY_RESOLVE_KEY} (spec
		 * D4: "no capability, no popular list at all"). Already ranked
		 * ({@see Popular_Settlement_Store::all_for_provider()} sorts by `order_count`
		 * DESC) — this method only narrows to `$country`, since the store itself is
		 * NOT country-scoped (one provider's rows can span every country it serves).
		 *
		 * MEASURED, not the plan's original guess: {@see Location_Record::region()}
		 * carries only `{ name, type }` — no key — so there is no single "region key"
		 * to carry per entry the way an earlier draft of this feature assumed. The
		 * mechanism the client actually needs for local region filtering is
		 * {@see Location_Record::ancestors()}, already present verbatim inside
		 * `record` below (the same flat ancestor-key SET
		 * {@see Location_Record::is_within()} already uses server-side, and
		 * `location-cascade.js`'s own `scopeKeyFor()` already resolves the selected
		 * region's key to compare against) — never re-derived or invented here.
		 *
		 * @since 2.0.2
		 *
		 * @param string $country ISO-3166 alpha-2 country code.
		 *
		 * @return array<int, array{key: string, label: string, level: string, record: array<string, mixed>}>
		 */
		public function get_popular_settlements_for_country( string $country ): array {
			$provider = $this->registry->get_active_provider();

			if ( null === $provider || ! in_array( Location_Provider::CAPABILITY_RESOLVE_KEY, $provider->get_capabilities(), true ) ) {
				return [];
			}

			$country = strtoupper( trim( $country ) );
			$mapped  = [];

			foreach ( $this->popular_settlement_store()->all_for_provider( $provider->get_id() ) as $entry ) {
				if ( $entry->country() !== $country ) {
					continue;
				}

				$record   = $entry->record();
				$mapped[] = [
					'key'    => $record->key(),
					'label'  => esc_html( $record->label() ),
					'level'  => $record->level(),
					'record' => $record->to_array(),
				];
			}

			return $mapped;
		}

		/**
		 * Resolves ONE SPECIFIC registered provider for a suggest level — the
		 * admin-override counterpart to {@see self::provider_for_level()}'s D15
		 * chosen -> bundled-fallback chain walk (issue #380).
		 *
		 * Where {@see self::provider_for_level()} lets the CHAIN pick a
		 * provider, this lets the CALLER name one explicitly (e.g. an admin
		 * previewing a provider other than the store's currently active one)
		 * and applies the exact same per-candidate eligibility check the chain
		 * itself uses — `is_configured()` plus
		 * {@see self::provider_serves_level()} — to that one named id instead
		 * of walking chosen -> fallback. A caller MUST already have confirmed
		 * the id is registered via {@see self::has_provider()} before treating
		 * a `null` return as "not eligible right now" rather than "unknown id"
		 * — this method itself does not distinguish the two, since both
		 * legitimately answer `null`.
		 *
		 * Applies the SAME `address_suggestions` store gate
		 * {@see self::provider_for_level()} applies for
		 * `Location_Record::LEVEL_ADDRESS` — an override must not bypass a
		 * store-wide switch the ordinary chain itself already honours.
		 * The one exception is a PINNED provider (`$pinned`): a settings-page
		 * field that names its own source (a records-table address column,
		 * #1603) is the merchant's admin tool, not the checkout's feature, so
		 * the checkout switch does not govern it.
		 *
		 * Deliberately bypasses {@see self::FILTER_PROVIDER_FOR_LEVEL}: that
		 * filter's own docblock documents it as filtering the D15 CHAIN's
		 * resolution specifically; an explicit override never walks that chain,
		 * so running the chain's filter over it would misrepresent what this
		 * method actually did.
		 *
		 * @since 2.0.2
		 *
		 * @param string      $provider_id Provider id (assumed already validated
		 *                                 via {@see self::has_provider()}).
		 * @param string      $level       One of {@see Location_Record::LEVELS}.
		 * @param string|null $country     ISO-3166 alpha-2 country code, or
		 *                                 `null` for the country-blind check.
		 * @param bool        $pinned      The provider was named by the field itself (#1603), so the
		 *                                 `address_suggestions` store gate is skipped. Default `false`.
		 *
		 * @return Location_Provider|null
		 *
		 * @throws \InvalidArgumentException When `$level` is not one of
		 *                                    {@see Location_Record::LEVELS}.
		 */
		public function provider_by_id( string $provider_id, string $level, ?string $country = null, bool $pinned = false ): ?Location_Provider {
			if ( ! in_array( $level, Location_Record::LEVELS, true ) ) {
				throw new \InvalidArgumentException(
					sprintf(
						'Location_Service::provider_by_id(): "level" must be one of %s, got "%s".',
						implode( ', ', Location_Record::LEVELS ),
						$level
					)
				);
			}

			if ( ! $pinned && Location_Record::LEVEL_ADDRESS === $level && ! $this->registry->get_address_suggestions_raw() ) {
				return null;
			}

			$candidate = $this->registry->get_providers()[ $provider_id ] ?? null;

			if ( null === $candidate || ! $candidate->is_configured() ) {
				return null;
			}

			return $this->provider_serves_level( $candidate, $level, $country ) ? $candidate : null;
		}

		/**
		 * Whether the D15 chain COULD serve one suggest LEVEL — bypassing
		 * BOTH the `address_suggestions` store gate {@see self::provider_for_level()}
		 * applies for `LEVEL_ADDRESS` AND {@see self::FILTER_PROVIDER_FOR_LEVEL}
		 * (Task 10; issue #362; design S3).
		 *
		 * Answers "could the chain serve this level if the store allowed it",
		 * deliberately NOT "does it right now" — {@see self::provider_for_level()}
		 * already answers that. This exists specifically for the admin
		 * settings surface ({@see \Woodev\Framework\Shipping\Location\Location_Provider_Registry::is_address_suggestions_available()}):
		 * deciding whether the `address_suggestions` control should be
		 * disabled needs the underlying CAPABILITY, not the runtime answer —
		 * a store where the switch is currently off must still see the
		 * control ENABLED (merely unchecked) whenever turning it back on
		 * would actually do something. Reading through
		 * {@see self::provider_for_level()} for that purpose would be
		 * self-defeating (it would always answer `null` for `address` while
		 * the switch is off, regardless of what the chain could otherwise
		 * resolve), and reading through the filter would let one plugin's
		 * request-scoped swap decide whether every OTHER merchant sees the
		 * control as available at all.
		 *
		 * Delegates straight to {@see self::resolve_provider_for_level()} —
		 * the same private chain walk {@see self::provider_for_level()}
		 * itself uses, minus that method's own gate and filter.
		 *
		 * @since 2.0.2
		 *
		 * @param string      $level   One of {@see Location_Record::LEVELS}.
		 * @param string|null $country ISO-3166 alpha-2 country code, or `null`
		 *                              for the country-blind chain walk.
		 *
		 * @return bool
		 *
		 * @throws \InvalidArgumentException When `$level` is not one of
		 *                                    {@see Location_Record::LEVELS}.
		 */
		public function is_level_servable( string $level, ?string $country = null ): bool {
			if ( ! in_array( $level, Location_Record::LEVELS, true ) ) {
				throw new \InvalidArgumentException(
					sprintf(
						'Location_Service::is_level_servable(): "level" must be one of %s, got "%s".',
						implode( ', ', Location_Record::LEVELS ),
						$level
					)
				);
			}

			return null !== $this->resolve_provider_for_level( $level, $country );
		}

		/**
		 * The chain-walk itself, before {@see self::FILTER_PROVIDER_FOR_LEVEL}
		 * runs — see {@see self::provider_for_level()} for the full contract.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Added the optional `$country` parameter.
		 *
		 * @param string      $level   Already-validated level.
		 * @param string|null $country ISO-3166 alpha-2 country code, or `null`.
		 *
		 * @return Location_Provider|null
		 */
		private function resolve_provider_for_level( string $level, ?string $country ): ?Location_Provider {
			$chosen = $this->registry->get_active_provider();

			if ( null !== $chosen && $chosen->is_configured() && $this->provider_serves_level( $chosen, $level, $country ) ) {
				return $chosen;
			}

			$fallback = $this->registry->get_providers()[ Location_Provider_Registry::DEFAULT_PROVIDER_ID ] ?? null;

			if ( null !== $fallback && $fallback->is_configured() && $this->provider_serves_level( $fallback, $level, $country ) ) {
				return $fallback;
			}

			return null;
		}

		/**
		 * Whether `$provider` is an eligible chain candidate for `$level`,
		 * optionally narrowed by `$country` — the joint check both
		 * {@see self::resolve_provider_for_level()} candidates run.
		 *
		 * `$country` given: `$provider` must ALSO cover it
		 * ({@see Location_Provider::get_countries()}) AND its per-country
		 * {@see Location_Provider::get_suggest_levels()} answer must include
		 * `$level`. `$country` omitted: no country check at all, and the
		 * country-blind (unnarrowed) level set decides — identical to this
		 * class's behavior before the `$country` parameter existed.
		 *
		 * PUBLIC (widened from `private`, #375/#377): {@see Location_Provider_Registry::register_settings()}
		 * reuses this EXACT predicate — never a hand-rolled one — to decide,
		 * for every registered (not just the active) provider, whether it
		 * serves `address` for the STORE's own country, when building the
		 * bundled default provider's `show_if` condition. Calling this
		 * instead of inlining `in_array( $level, $provider->get_suggest_levels( $country ), true )`
		 * matters: the country-coverage gate above (`get_countries()`) is
		 * NOT part of `get_suggest_levels()` itself, and a caller skipping
		 * it would silently disagree with every other D15 chain-walk call
		 * site in this class.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Widened from `private` to `public` (#375/#377) so
		 *              {@see Location_Provider_Registry} can reuse it for a
		 *              non-active, arbitrary provider.
		 *
		 * @param Location_Provider $provider Candidate provider.
		 * @param string            $level    One of {@see Location_Record::LEVELS}.
		 * @param string|null       $country  ISO-3166 alpha-2 country code, or `null`.
		 *
		 * @return bool
		 */
		public function provider_serves_level( Location_Provider $provider, string $level, ?string $country ): bool {
			if ( null === $country ) {
				return in_array( $level, $provider->get_suggest_levels(), true );
			}

			$normalized = strtoupper( trim( $country ) );

			if ( ! in_array( $normalized, $provider->get_countries(), true ) ) {
				return false;
			}

			return in_array( $level, $provider->get_suggest_levels( $normalized ), true );
		}

		/**
		 * Walks the D15 chain (chosen → bundled fallback → null) for the
		 * {@see Location_Provider::CAPABILITY_LIST} capability (Task 13) — the
		 * `GET woodev/v1/location/list` route's own provider resolution, mirroring
		 * {@see self::provider_for_level()}'s shape exactly but gating on the
		 * `list` capability instead of a suggest level. `list_localities()` is
		 * NOT itself a per-level D15 fallback concept the way `suggest()` is
		 * (spec D15 is specifically about per-LEVEL suggest support); this chain
		 * exists so `/location/list` degrades the same forgiving way `/suggest`
		 * does when the CHOSEN provider cannot enumerate but the bundled fallback
		 * theoretically could (today: never — DaData has no `list` capability at
		 * all — but the chain costs nothing to keep consistent with every other
		 * D15-shaped resolution in this façade, and a future `list`-capable
		 * bundled provider would be served correctly with zero caller changes).
		 *
		 * `$country` (optional): when given, a candidate is eligible only when it
		 * ALSO covers it ({@see Location_Provider::get_countries()}) — mirrors
		 * {@see self::provider_serves_level()}'s own country check. Omitted: no
		 * country check, only the capability itself decides (used by
		 * {@see Location_Provider_Registry::get_offered_field_modes()}'s own
		 * gate, which is intentionally country-blind — mode OFFERING is a
		 * store-wide decision, not a per-country one).
		 *
		 * @since 2.0.2
		 *
		 * @param string|null $country ISO-3166 alpha-2 country code, or `null`
		 *                             for the country-blind chain walk.
		 *
		 * @return Location_Provider|null
		 */
		public function provider_for_list( ?string $country = null ): ?Location_Provider {
			$chosen = $this->registry->get_active_provider();

			if ( null !== $chosen && $chosen->is_configured() && $this->provider_serves_list( $chosen, $country ) ) {
				return $chosen;
			}

			$fallback = $this->registry->get_providers()[ Location_Provider_Registry::DEFAULT_PROVIDER_ID ] ?? null;

			if ( null !== $fallback && $fallback->is_configured() && $this->provider_serves_list( $fallback, $country ) ) {
				return $fallback;
			}

			return null;
		}

		/**
		 * Whether `$provider` is an eligible {@see self::provider_for_list()}
		 * candidate: declares {@see Location_Provider::CAPABILITY_LIST} and,
		 * when `$country` is given, also covers it.
		 *
		 * @since 2.0.2
		 *
		 * @param Location_Provider $provider Candidate provider.
		 * @param string|null       $country  ISO-3166 alpha-2 country code, or `null`.
		 *
		 * @return bool
		 */
		private function provider_serves_list( Location_Provider $provider, ?string $country ): bool {
			if ( ! in_array( Location_Provider::CAPABILITY_LIST, $provider->get_capabilities(), true ) ) {
				return false;
			}

			if ( null === $country ) {
				return true;
			}

			return in_array( strtoupper( trim( $country ) ), $provider->get_countries(), true );
		}

		/**
		 * Gets the field-presentation modes the store setting is currently
		 * allowed to offer (Task 13; spec D7) — thin pass-through to
		 * {@see Location_Provider_Registry::get_offered_field_modes()}.
		 *
		 * @since 2.0.2
		 *
		 * @return string[]
		 */
		public function get_offered_field_modes(): array {
			return $this->registry->get_offered_field_modes();
		}

		/**
		 * Gets the store's REGION-level field-presentation mode (issue #380 —
		 * split from the legacy single mode) — thin pass-through to
		 * {@see Location_Provider_Registry::get_field_mode_region()}, clamped
		 * against {@see self::get_offered_field_modes()} (and, on TOP of
		 * that, against `region_field` being removed — issue #369 closure)
		 * so a stale saved value can never name a mode the current active
		 * provider does not back.
		 *
		 * @since 2.0.2
		 *
		 * @return string
		 */
		public function get_field_mode_region(): string {
			return $this->registry->get_field_mode_region();
		}

		/**
		 * Gets the store's SETTLEMENT (НП) level field-presentation mode
		 * (issue #380 — split from the legacy single mode) — thin
		 * pass-through to {@see Location_Provider_Registry::get_field_mode_settlement()},
		 * clamped against {@see self::get_offered_field_modes()} exactly like
		 * {@see self::get_field_mode_region()} — but without that method's
		 * `region_field` clamp.
		 *
		 * @since 2.0.2
		 *
		 * @return string
		 */
		public function get_field_mode_settlement(): string {
			return $this->registry->get_field_mode_settlement();
		}

		/**
		 * Whether the merchant has opted in to letting the customer submit a
		 * settlement value the active provider does not carry (#528) — thin
		 * pass-through to {@see Location_Provider_Registry::is_custom_settlement_allowed()}.
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		public function is_custom_settlement_allowed(): bool {
			return $this->registry->is_custom_settlement_allowed();
		}

		/**
		 * Whether the checkout clears an address section's street and postcode
		 * fields when the customer changes that section's settlement (s160) —
		 * thin pass-through to {@see Location_Provider_Registry::is_clear_address_on_change_enabled()}.
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		public function is_clear_address_on_change_enabled(): bool {
			return $this->registry->is_clear_address_on_change_enabled();
		}

		/**
		 * Whether the merchant removed the checkout's region field (issue #1069) — thin
		 * pass-through to {@see Location_Provider_Registry::is_region_field_removed()}.
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		public function is_region_field_removed(): bool {
			return $this->registry->is_region_field_removed();
		}

		/**
		 * Whether the `related-list` mode's own region injector
		 * ({@see Location_Provider_Registry::inject_related_list_states()})
		 * itself wrote `$country`'s `woocommerce_states` options THIS request AND
		 * those options are still what WooCommerce is serving right now — thin
		 * pass-through to {@see Location_Provider_Registry::owns_region_states()}.
		 *
		 * This is the precision {@see \Woodev\Framework\Shipping\Checkout\Checkout_Config::build_location_block()}
		 * needs for the issue #294 arbitration: a non-empty state list for a
		 * country can come from WooCommerce's own native list, a plugin's §8
		 * carrier takeover, OR this layer's own related-list injection — only
		 * the last one is NOT a conflict, and only when nothing ran AFTER this
		 * layer's injector to clobber it (PR #304 review finding 3).
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Takes the caller's own FINAL `woocommerce_states` read
		 *              (PR #304 review finding 3) — see
		 *              {@see Location_Provider_Registry::owns_region_states()}'s
		 *              own docblock for why.
		 *
		 * @param string                $country      ISO-3166 alpha-2 country code, any case/whitespace.
		 * @param array<string, string> $final_states The country's FINAL registered WC states.
		 *
		 * @return bool
		 */
		public function owns_region_states( string $country, array $final_states ): bool {
			return $this->registry->owns_region_states( $country, $final_states );
		}
	}

endif;
