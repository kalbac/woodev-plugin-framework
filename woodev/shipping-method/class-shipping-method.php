<?php
/**
 * Woodev Shipping Method
 *
 * Base shipping method class providing common functionality for all
 * shipping method types (courier, pickup, postal).
 *
 * @since 1.5.0
 */

namespace Woodev\Framework\Shipping;

use Woodev\Framework\Shipping\Location\{City_Limit, City_Limit_Form, Location_Record};
use Woodev\Framework\Shipping\Pickup\Point_Source;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( '\\Woodev\\Framework\\Shipping\\Shipping_Method' ) ) :

	abstract class Shipping_Method extends \WC_Shipping_Method {

		/**
		 * Courier delivery type
		 */
		const TYPE_COURIER = 'courier';

		/**
		 * Pickup point delivery type
		 */
		const TYPE_PICKUP = 'pickup';

		/**
		 * Postal delivery type
		 */
		const TYPE_POSTAL = 'postal';

		/**
		 * Method classes already reported by {@see self::ensure_method_title()}.
		 *
		 * @var array<string, true>
		 */
		private static $method_title_reported = [];

		const SHIPPING_CLASS_NONE = 'none';

		const SHIPPING_CLASS_ANY = 'any';

		/**
		 * Shipping zones feature
		 */
		const FEATURE_SHIPPING_ZONES = 'shipping-zones';

		/**
		 * Instance settings feature
		 */
		const FEATURE_INSTANCE_SETTINGS = 'instance-settings';

		const FEATURE_SHIPPING_CLASSES = 'shipping-classes';

		/**
		 * Box-packing feature: lets the method combine package contents into parcels.
		 */
		const FEATURE_BOX_PACKING = 'box-packing';

		/**
		 * COD (cash-on-delivery) payment support feature.
		 */
		const FEATURE_COD = 'cod';

		/**
		 * Insurance feature: adds the instance mode and the shared quote/order resolver.
		 */
		const FEATURE_INSURANCE = 'insurance';

		/**
		 * Yandex's installed-site setting key and values, preserved for migration.
		 */
		const OPTION_INSURANCE = 'include_insurance';
		const INSURANCE_NONE = 'none';
		const INSURANCE_ALWAYS = 'always';
		const INSURANCE_DELIVERY_PAYMENT = 'delivery_payment';

		/**
		 * Declared-value support feature.
		 */
		const FEATURE_DECLARED_VALUE = 'declared-value';

		/**
		 * Rate-cache feature: successful rates of this method may be reused for a few minutes.
		 *
		 * OFF unless declared. Declaring it is a promise that {@see self::get_rate_cache_context()}
		 * names every input the carrier's price depends on (#958).
		 */
		const FEATURE_RATE_CACHE = 'rate-cache';

		/**
		 * Gateway-dependent price feature: the carrier's price depends on WHICH payment gateway is chosen, not
		 * only on cash on delivery against prepayment.
		 *
		 * Without it the rate-cache key holds a cash-on-delivery flag, so all prepaid gateways share one cached
		 * rate; with it the key holds the gateway id ({@see self::get_rate_cache_context()}). It shapes the cache
		 * key only: the recalculation on a change of payment method is switched on by
		 * {@see self::declares_payment_dependent_price()}, so such a method declares both. A markup limited to
		 * some gateways ({@see self::FEATURE_FEE_PAYMENTS}) is keyed on its own (`fee_applies`) and does not need it.
		 *
		 * @since 2.1.20
		 */
		const FEATURE_GATEWAY_DEPENDENT_PRICE = 'gateway-dependent-price';

		/**
		 * Fee-by-payment-method feature: the instance gets a `fee_payments` control, and the carrier asks
		 * {@see self::fee_applies_for_package()} (or calls {@see self::apply_fee_for_package()}) before it
		 * adds its fee. OFF unless declared (#1144).
		 */
		const FEATURE_FEE_PAYMENTS = 'fee-payments';

		/**
		 * Cost-limits feature, for a carrier whose price is CALCULATED (by the carrier's API): the instance
		 * gets a `min_cost` and a `max_cost` control, and the framework raises or lowers the finished rate
		 * to them ({@see self::apply_cost_limits()}). Equal limits make the price effectively fixed, which
		 * is why there is no separate «fixed price» option. OFF unless declared; a carrier whose merchant
		 * types the price himself must not declare it.
		 */
		const FEATURE_COST_LIMITS = 'cost-limits';

		/**
		 * Instance setting holding the lowest cost the customer may pay — the Yandex plugin's key, so a migration carries it 1:1.
		 */
		const OPTION_MIN_COST = 'min_cost';

		/**
		 * Instance setting holding the highest cost the customer may pay — the Yandex plugin's key.
		 */
		const OPTION_MAX_COST = 'max_cost';

		/**
		 * Markup feature: the instance gets a «Наценка» control (a fixed amount or a percentage) and the base of the
		 * percentage, and the framework adds the markup to the carrier's price ({@see self::apply_price_features()}).
		 * When the method also declared {@see self::FEATURE_FEE_PAYMENTS}, the markup applies only for the chosen
		 * payment methods. OFF unless declared.
		 *
		 * @since 2.0.19
		 */
		const FEATURE_MARKUP = 'markup';

		/**
		 * Instance setting holding the markup: a fixed amount or a percentage, `100` or `10%` — the Yandex and CDEK key.
		 *
		 * Every price-feature option below is read through `static::`, so a carrier whose installed sites store the value
		 * under another key redefines the constant in its method class and keeps the stored values without a migration.
		 *
		 * @since 2.0.19
		 */
		const OPTION_MARKUP = 'fee';

		/**
		 * Instance setting holding what a percentage markup is a percentage of: `order` (the order amount, the default)
		 * or `shipping` (the carrier's price) — the Yandex and CDEK key and values.
		 *
		 * @since 2.0.19
		 */
		const OPTION_MARKUP_BASE = 'fee_type';

		/**
		 * Free-shipping feature: the instance gets a «Бесплатная доставка от» order amount and, while the shop uses
		 * coupons, a switch that honours a free-shipping coupon; the framework then makes the rate free. OFF unless
		 * declared.
		 *
		 * @since 2.0.19
		 */
		const FEATURE_FREE_SHIPPING = 'free-shipping';

		/**
		 * Instance setting holding the order amount above which delivery is free — the Yandex key (CDEK stores it as `free`).
		 *
		 * @since 2.0.19
		 */
		const OPTION_FREE_SHIPPING_FROM = 'free_cost';

		/**
		 * Instance setting (`yes`/`no`) telling whether a free-shipping coupon makes the method free — the Yandex and CDEK key.
		 *
		 * @since 2.0.19
		 */
		const OPTION_FREE_SHIPPING_COUPON = 'coupon_free_shipping';

		/**
		 * Instance setting (`yes`/`no`, default `no`) telling that the free-shipping threshold is measured on the cart
		 * subtotal BEFORE the coupon discounts, as it was before 2.1.9. Off, the threshold is measured after them, the
		 * way WooCommerce's Free shipping does.
		 *
		 * @since 2.1.9
		 */
		const OPTION_FREE_SHIPPING_BEFORE_DISCOUNT = 'free_before_discount';

		/**
		 * Rounding feature: the instance gets a rounding mode and a step, and the framework rounds the price the
		 * customer sees. OFF unless declared.
		 *
		 * @since 2.0.19
		 */
		const FEATURE_ROUNDING = 'rounding';

		/**
		 * Instance setting holding the rounding mode: `none`, `ceil`, `floor` or `round` — the Yandex and CDEK key and values.
		 *
		 * @since 2.0.19
		 */
		const OPTION_ROUNDING = 'round_cost';

		/**
		 * Instance setting holding the rounding step: `10`, `100` or `round` (whole units) — the Yandex and CDEK key and values.
		 *
		 * @since 2.0.19
		 */
		const OPTION_ROUNDING_STEP = 'round_cost_range';

		/**
		 * Delivery-time feature: the instance gets a switch that shows or hides the delivery period and a number of
		 * extra days added to both ends of it. The framework applies them to the days a carrier reported through
		 * {@see Shipping_Rate::with_delivery_days()}. OFF unless declared.
		 *
		 * @since 2.0.19
		 */
		const FEATURE_DELIVERY_TIME = 'delivery-time';

		/**
		 * Instance setting (`yes`/`no`, `yes` by default) telling whether the customer sees the delivery period — the CDEK key.
		 *
		 * @since 2.0.19
		 */
		const OPTION_SHOW_DELIVERY_TIME = 'show_delivery_time';

		/**
		 * Instance setting holding the whole days added to the delivery period — the CDEK key.
		 *
		 * @since 2.0.19
		 */
		const OPTION_EXTRA_DELIVERY_DAYS = 'additional_time';

		/**
		 * Order-amount-limits feature: the instance gets a minimum and a maximum order amount, and the framework does
		 * not offer the method when the order amount is outside them (both bounds are inclusive; empty or 0 is no
		 * bound). The check is part of availability, so it runs before the rate cache, the packing and any carrier call.
		 * OFF unless declared.
		 *
		 * @since 2.0.19
		 */
		const FEATURE_ORDER_AMOUNT_LIMITS = 'order-amount-limits';

		/**
		 * Instance setting holding the order amount below which the method is not offered — the Yandex key (CDEK stores it
		 * as `min_price`). Named for the ORDER so it cannot be taken for {@see self::OPTION_MIN_COST}, the limit on the
		 * delivery price.
		 *
		 * @since 2.0.19
		 */
		const OPTION_MIN_ORDER_AMOUNT = 'min_order_cost';

		/**
		 * Instance setting holding the order amount above which the method is not offered — the Yandex key (CDEK stores
		 * it as `max_price`).
		 *
		 * @since 2.0.19
		 */
		const OPTION_MAX_ORDER_AMOUNT = 'max_order_cost';

		/**
		 * City-limit feature: the instance gets a mode («Доступен только в городах» / «Недоступен в городах») and
		 * a list of cities, and the framework hides the method from a customer whose city the limit excludes
		 * ({@see City_Limit}). OFF unless declared; a method with no customer-chosen city (a postal one that
		 * ships anywhere) has no use for it. Needs the location layer to search cities.
		 */
		const FEATURE_CITY_LIMIT = 'city-limit';

		/**
		 * The carrier quotes in the SHOP currency: while the buyer pays in another one, {@see self::rate_package()}
		 * receives the package with its amounts converted back ({@see Shop_Currency}), and the cost it returns is in the
		 * shop currency. A carrier asked to quote in a currency must be asked for the shop currency
		 * (`get_option( 'woocommerce_currency' )`, never `get_woocommerce_currency()`). The products on the lines are
		 * the exception: their prices answer in the active currency.
		 *
		 * The same holds for the export of an order placed in another currency: the declared value and the services
		 * resolved for it come in the shop currency, and the carrier's own order request must convert whatever it reads
		 * off the order itself ({@see Order\Order_Currency}, {@see Order\Carrier_Order_Lines::from_order_in_shop_currency()}).
		 *
		 * OFF unless declared: a method written to read the buyer's amounts keeps receiving them, also when another
		 * plugin on the site brought a newer framework copy. The framework's own checks (the free-shipping threshold,
		 * the order-amount limits) are measured in the shop currency either way.
		 *
		 * @since 2.1.40
		 * @since 2.1.42 Covers the export of a foreign-currency order.
		 */
		const FEATURE_SHOP_CURRENCY = 'shop-currency';

		/**
		 * Instance setting holding the codes of the chosen additional services — a plain list of strings, the
		 * v1 CDEK plugin's key and shape (`services`), so a migration carries it 1:1 (#1145). Only the codes
		 * are stored; a service's parameter is computed, never typed.
		 */
		const OPTION_SERVICES = 'services';

		/**
		 * Shipping-line meta key holding the QUOTED additional services (#1145) — a JSON string
		 * `{"version":1,"services":[{"code","name","parameter"}, …]}`, the resolved list of the quote the
		 * customer paid for. The leading underscore hides it in WooCommerce's customer-facing formatted item meta;
		 * the admin order screen uses its separate `woocommerce_hidden_order_itemmeta` list.
		 *
		 * Written as rate meta ({@see Shipping_Rate::get_meta_data()}), so WooCommerce's checkout copies it onto
		 * the order's shipping line like any other rate meta, and the admin order wizard copies it again when it
		 * re-quotes. {@see self::resolve_services_for_order()} reads it back. A method that declared no service
		 * writes nothing; a quote of «no service» writes an EMPTY list, so a later settings change cannot add a
		 * charge the customer never saw. A NEW data contract: the key and the `version` are never renamed.
		 */
		const META_QUOTED_SERVICES = '_woodev_quoted_services';

		/**
		 * Order-item meta keys hidden from the admin order screen and customer-facing order item displays.
		 *
		 * Carrier methods may override this declaration and merge their keys with the parent list.
		 *
		 * @since 2.0.2
		 *
		 * @return string[]
		 */
		public static function get_hidden_order_item_meta_keys(): array {
			return [
				self::META_QUOTED_SERVICES,
				Delivery_On_Receipt::META_AMOUNT,
				Delivery_On_Receipt::META_TAX,
				Delivery_On_Receipt::META_GATEWAY,
			];
		}

		/**
		 * The features whose declaration changes what {@see self::init_form_fields()} builds.
		 *
		 * Exactly these gate a control there. The rest declare intent and shape no form, so
		 * {@see self::add_support()} must not pay for a rebuild on their account.
		 *
		 * @since 2.0.2
		 * @since 2.0.19 The four price features.
		 */
		private const FORM_SHAPING_FEATURES = [
			self::FEATURE_SHIPPING_CLASSES,
			self::FEATURE_BOX_PACKING,
			self::FEATURE_FEE_PAYMENTS,
			self::FEATURE_COST_LIMITS,
			self::FEATURE_INSURANCE,
			self::FEATURE_CITY_LIMIT,
			self::FEATURE_MARKUP,
			self::FEATURE_FREE_SHIPPING,
			self::FEATURE_ROUNDING,
			self::FEATURE_DELIVERY_TIME,
			self::FEATURE_ORDER_AMOUNT_LIMITS,
		];

		/**
		 * Whether {@see self::init_form_fields()} is running right now.
		 *
		 * Read by {@see self::add_support()}, which must not rebuild the form underneath a pass
		 * that is about to assign over its result.
		 *
		 * @since 2.0.2
		 *
		 * @var bool
		 */
		private bool $building_form_fields = false;

		/**
		 * Whether a form-shaping feature was declared while the form was being built.
		 *
		 * @since 2.0.2
		 *
		 * @var bool
		 */
		private bool $pending_form_rebuild = false;

		/**
		 * @var array<string, array{package_hash: string, reason_code: string, message: string, context?: array}> Hidden method reasons for this request.
		 */
		private static array $hidden_reasons = [];

		/**
		 * Plugin id + reason code pairs already written to the log in this request (#1557), so a reason that
		 * is reported on every package and rate refresh is logged once.
		 *
		 * @var array<string, true>
		 */
		private static array $logged_hidden_reasons = [];

		/**
		 * The shipping plugins of this process by plugin id — asked LIVE whether their debug mode is on when the
		 * hint is rendered (#68). A reason is shown only if the plugin that reported it has «Логирование» on, and
		 * a session-cached reason must follow a merchant who switches it, so the flag is never stored with the reason.
		 *
		 * @var array<string, Shipping_Plugin>
		 */
		private static array $hidden_reason_plugins = [];

		/**
		 * WooCommerce session key for reasons belonging to session-cached package rates.
		 */
		private const HIDDEN_REASONS_SESSION_KEY = 'woodev_shipping_hidden_reasons';

		/**
		 * @var string|null Package/method key while rate_package() is running.
		 */
		private ?string $active_hidden_reason_key = null;

		/**
		 * @var string|null Package/method key for the current calculate_shipping() call.
		 */
		private ?string $calculation_hidden_reason_key = null;

		/**
		 * Whether {@see self::get_admin_rates_for_package()} is running on this instance right now.
		 *
		 * The narrow context flag the REST/admin veto in {@see self::should_send_cart_api_request()}
		 * yields to (#965, spec D2 «Mine 1»): per instance and per call, never a global relaxation.
		 *
		 * @since 2.0.2
		 *
		 * @var bool
		 */
		private bool $admin_rate_calculation = false;

		/**
		 * Why this instance refused the admin order wizard's last calculation, `null` when it said nothing.
		 *
		 * An admin REST request has no WooCommerce session, so the checkout's per-package registry of reasons
		 * cannot hold it; it stays on the instance until the next admin calculation (#1818).
		 *
		 * @var string|null
		 */
		private ?string $admin_hidden_reason = null;

		/**
		 * Stands in for the package/method key during an admin calculation, so the framework's own refusals
		 * are reported there too.
		 */
		private const ADMIN_HIDDEN_REASON_KEY = 'admin';

		/**
		 * Gets the unique method identifier.
		 *
		 * Used for WC registration. Must be unique across all methods.
		 *
		 * @since 1.5.0
		 *
		 * @return string method ID
		 */
		abstract public static function get_method_id(): string;

		/**
		 * Gets the delivery type for this method.
		 *
		 * @since 1.5.0
		 *
		 * @return string one of TYPE_COURIER, TYPE_PICKUP, TYPE_POSTAL
		 */
		abstract public function get_delivery_type(): string;

		/**
		 * Constructor.
		 *
		 * @since 1.5.0
		 * @since 2.0.2 Applies the merchant's `title` option to `$this->title` (#768).
		 *
		 * @param int $instance_id shipping method instance ID
		 */
		public function __construct( $instance_id = 0 ) {

			parent::__construct( $instance_id );

			$this->id = static::get_method_id();

			$this->get_plugin()->set_shipping_method( $this->get_method_id(), $this );

			/*
			 * MERGE, never overwrite — the subclass has already run at this point.
			 *
			 * A shipping method declares its features the way WooCommerce's own methods do:
			 * `$this->supports = [ … ]` in its constructor, BEFORE calling this one. An
			 * unconditional assignment here threw that away silently, and the loss was
			 * invisible because every fixture happened to declare exactly the two features
			 * this line re-added.
			 *
			 * Measured on the rig, #567, all three ways a plugin could try:
			 *
			 *   pre-set `$this->supports` with FEATURE_BOX_PACKING  -> supports_box_packing() FALSE
			 *   add_support() after construction                    -> TRUE, but NO control
			 *   add_support() + a manual init_form_fields() re-run   -> control appears
			 *
			 * So neither documented path produced the setting, and the `supports_box_packing()`
			 * and `supports_shipping_classes()` branches in `init_form_fields()` below were
			 * dead code for every plugin — which is why no fixture could reach «Алгоритм
			 * упаковки» on the rig at all.
			 *
			 * `WC_Shipping_Method::$supports` defaults to `[ 'settings' ]`, so a subclass that
			 * declares NOTHING arrives here carrying that. It is dropped, deliberately: keeping
			 * it would flip `WC_Shipping_Method::has_settings()` to true for a method with no
			 * instance id, which is a different change from this fix and one nothing asked for.
			 * A subclass that declares `'settings'` alongside anything else keeps it.
			 */
			$declared = is_array( $this->supports ) && [ 'settings' ] !== $this->supports ? $this->supports : [];

			$this->supports = array_values(
				array_unique(
					array_merge(
						[
							self::FEATURE_SHIPPING_ZONES,
							self::FEATURE_INSTANCE_SETTINGS,
						],
						$declared
					)
				)
			);

			// Load form fields
			$this->init_form_fields();

			// Initialize and load settings
			$this->init_settings();

			/*
			 * Apply the merchant's own title.
			 *
			 * `WC_Shipping_Method::get_title()` returns `$this->title` with no fallback of
			 * any kind, so leaving the property unset leaves the method NAMELESS in the
			 * shipping-zone table and on the checkout — while `init_form_fields()` above
			 * still shows the merchant a Title control. The v1 framework did assign it
			 * here; the v2 rewrite dropped the line, and no fixture noticed because every
			 * plugin that reached a browser assigned `$this->title` in its own constructor
			 * (#768).
			 *
			 * A subclass that still does so wins: its assignment runs after this one.
			 */
			$this->title = (string) $this->get_option( 'title', $this->get_title_fallback() );

			$this->ensure_method_title();

			// admin only
			if ( is_admin() ) {
				add_action( 'woocommerce_update_options_shipping_' . $this->id, [ $this, 'process_admin_options' ] );
			}
		}

		/**
		 * Guarantees a non-empty `$method_title`.
		 *
		 * WooCommerce shows `$method_title` (the admin-facing name) in the «Create shipping method» modal and
		 * in the zone's method list; empty, the card is blank and the merchant cannot tell what they are adding.
		 * A carrier must set it (and `$method_description`), like `$this->supports`, BEFORE calling the parent
		 * constructor. When it did not, this falls back to the method's default title for its delivery type
		 * ({@see self::get_default_title()}), then to the capitalised method id — and reports a
		 * `_doing_it_wrong()` (visible with WP_DEBUG) once per class so the carrier author notices.
		 *
		 * @since 2.0.2
		 *
		 * @return void
		 */
		protected function ensure_method_title(): void {

			if ( '' !== trim( (string) $this->method_title ) ) {
				return;
			}

			$fallback = $this->get_default_title();

			if ( '' === $fallback ) {
				$fallback = ucfirst( (string) $this->id );
			}

			$this->method_title = $fallback;

			if ( isset( self::$method_title_reported[ static::class ] ) ) {
				return;
			}

			self::$method_title_reported[ static::class ] = true;

			_doing_it_wrong(
				static::class . '::$method_title',
				sprintf(
					'The shipping method "%1$s" did not set $method_title, so WooCommerce would show it nameless. Set $this->method_title (and $this->method_description) before calling parent::__construct(); "%2$s" is used for now.',
					esc_html( (string) $this->id ),
					esc_html( $fallback )
				),
				'2.0.2'
			);
		}

		/**
		 * Gets the title to use when the merchant has left the Title field empty.
		 *
		 * An empty title is exactly the symptom being fixed, so the fallback must not be
		 * empty either. {@see self::get_default_title()} covers the three delivery types;
		 * `$method_title` — the name the plugin registered the method under — covers a
		 * method whose type is none of them.
		 *
		 * @since 2.0.2
		 *
		 * @return string
		 */
		protected function get_title_fallback(): string {

			$fallback = $this->get_default_title();

			return '' !== $fallback ? $fallback : (string) $this->method_title;
		}

		public function init_form_fields() {

			$this->instance_form_fields = [

				'title'       => [
					'title'    => esc_html__( 'Title', 'woodev-plugin-framework' ),
					'type'     => 'text',
					'desc_tip' => esc_html__(
						'Shipping method title that the customer will see during checkout.',
						'woodev-plugin-framework'
					),
					'default'  => $this->get_default_title(),
				],

				'description' => [
					'title'       => esc_html__( 'Description', 'woodev-plugin-framework' ),
					'type'        => 'textarea',
					'desc_tip'    => esc_html__( 'This text is shown to the customer under the method name in the order form. Leave empty to hide it.', 'woodev-plugin-framework' ),
					'default'     => $this->get_default_description(),
					'css'         => 'max-width:400px;',
					'placeholder' => esc_attr__( 'Enter description here', 'woodev-plugin-framework' ),
				],
			];

			$this->instance_form_fields = array_merge( $this->instance_form_fields, $this->get_method_form_fields() );

			if ( $this->supports_shipping_classes() ) {

				$this->instance_form_fields['shipping_class_id'] = [
					'title'    => esc_html__( 'Shipping class', 'woodev-plugin-framework' ),
					'type'     => 'select',
					'class'    => 'wc-enhanced-select',
					'default'  => self::SHIPPING_CLASS_ANY,
					'options'  => $this->get_shipping_classes_options(),
					'desc_tip' => esc_html__( 'Select the shipping class that this method applies to.', 'woodev-plugin-framework' ),
				];
			}

			if ( $this->supports_box_packing() ) {

				$inherits_packing = $this->get_plugin()->uses_boxes();
				$packing_default = $inherits_packing ? 'default' : 'separately';
				$inherited_option = $inherits_packing ? [ 'default' => __( 'Как в настройках плагина', 'woodev-plugin-framework' ) ] : [];
				$this->instance_form_fields['packing_algorithm'] = [
					'title'    => esc_html__( 'Способ упаковки', 'woodev-plugin-framework' ),
					'type'     => 'select',
					'class'    => 'wc-enhanced-select',
					'default'  => $packing_default,
					'options'  => $inherited_option + Settings\Packaging_Settings::packing_options(),
					'desc_tip' => esc_html__( 'How cart items are combined into parcels before rate calculation.', 'woodev-plugin-framework' ),
				];
				$this->instance_form_fields['unpacked_algorithm'] = [
					'title' => __( 'Непоместившиеся товары', 'woodev-plugin-framework' ),
					'type' => 'select',
					'default' => $packing_default,
					'options' => $inherited_option + Settings\Packaging_Settings::leftover_options(),
					'desc_tip' => __( 'Как упаковывать товары, которые не поместились в коробки?', 'woodev-plugin-framework' ),
					// «as in the plugin's settings» leaves the choice to the carrier default, which is read when the form is built
					'show_if' => function (): array {
						return $this->get_leftovers_show_if();
					},
				];
			}

			// markup, free shipping and rounding, in the order the framework applies them to the rate
			$this->instance_form_fields = array_merge( $this->instance_form_fields, $this->get_price_feature_form_fields() );

			if ( $this->supports_order_amount_limits() ) {
				$this->instance_form_fields = array_merge( $this->instance_form_fields, $this->get_order_amount_limit_form_fields() );
			}

			if ( $this->supports_fee_payments() ) {

				// the options are filled in when the control is rendered — see generate_multiselect_html()
				$this->instance_form_fields[ Fee_Payments::OPTION_KEY ] = [
					'title'             => __( 'Оплата с наценкой', 'woodev-plugin-framework' ),
					'type'              => 'multiselect',
					'class'             => 'wc-enhanced-select',
					'css'               => 'width: 400px;',
					'default'           => [],
					'options'           => [],
					'desc_tip'          => __( 'Наценка на доставку применяется только если покупатель выбрал один из этих способов оплаты. Оставьте поле пустым, чтобы наценка применялась всегда.', 'woodev-plugin-framework' ),
					'custom_attributes' => [
						'data-placeholder' => __( 'Любой способ оплаты', 'woodev-plugin-framework' ),
					],
				];
			}

			if ( $this->supports_insurance() ) {

				$this->instance_form_fields[ self::OPTION_INSURANCE ] = [
					'title'    => __( 'Учитывать страховку', 'woodev-plugin-framework' ),
					'type'     => 'select',
					'class'    => 'wc-enhanced-select',
					'default'  => $this->get_default_insurance_mode(),
					'options'  => [
						self::INSURANCE_NONE             => __( 'Нет', 'woodev-plugin-framework' ),
						self::INSURANCE_ALWAYS           => __( 'Всегда', 'woodev-plugin-framework' ),
						self::INSURANCE_DELIVERY_PAYMENT => __( 'Только при оплате при получении', 'woodev-plugin-framework' ),
					],
					'desc_tip' => __( 'Включать страховку в стоимость доставки. Объявленная стоимость — стоимость товаров в этой посылке после скидок, без налогов и стоимости доставки.', 'woodev-plugin-framework' ),
				];
			}

			// rendered only when the carrier declared a service the merchant can pick (#1145)
			$selectable_services = $this->get_selectable_services();

			if ( [] !== $selectable_services ) {

				$this->instance_form_fields[ self::OPTION_SERVICES ] = [
					'title'             => __( 'Дополнительные услуги', 'woodev-plugin-framework' ),
					'type'              => 'multiselect',
					'class'             => 'wc-enhanced-select',
					'css'               => 'width: 400px;',
					'default'           => [],
					'options'           => array_map(
						static function ( Carrier_Service $service ): string {
							return $service->get_name();
						},
						$selectable_services
					),
					'desc_tip'          => __( 'Выбранные услуги учитываются в стоимости доставки и передаются перевозчику вместе с заказом.', 'woodev-plugin-framework' ),
					'custom_attributes' => [
						'data-placeholder' => __( 'Без дополнительных услуг', 'woodev-plugin-framework' ),
					],
				];
			}

			if ( $this->supports_cost_limits() ) {

				$this->instance_form_fields[ self::OPTION_MIN_COST ] = [
					'title'       => __( 'Минимальная стоимость доставки', 'woodev-plugin-framework' ),
					'type'        => 'price',
					'default'     => '',
					'placeholder' => __( 'Не ограничено', 'woodev-plugin-framework' ),
					'desc_tip'    => __( 'Если стоимость, рассчитанная перевозчиком, окажется ниже этого значения, покупатель заплатит указанную сумму. Если указать одинаковые минимум и максимум, стоимость доставки будет фиксированной. Бесплатная доставка остаётся бесплатной.', 'woodev-plugin-framework' ),
				];

				$this->instance_form_fields[ self::OPTION_MAX_COST ] = [
					'title'       => __( 'Максимальная стоимость доставки', 'woodev-plugin-framework' ),
					'type'        => 'price',
					'default'     => '',
					'placeholder' => __( 'Не ограничено', 'woodev-plugin-framework' ),
					'desc_tip'    => __( 'Если стоимость, рассчитанная перевозчиком, окажется выше этого значения, покупатель заплатит указанную сумму. Оставьте поле пустым, чтобы не ограничивать стоимость.', 'woodev-plugin-framework' ),
				];
			}

			if ( $this->supports_delivery_time() ) {
				$this->instance_form_fields = array_merge( $this->instance_form_fields, $this->get_delivery_time_form_fields() );
			}

			if ( $this->supports_city_limit() ) {

				// the cities control is a custom field type; its renderer is hooked once for every method that uses it
				City_Limit_Form::register();

				$this->instance_form_fields = array_merge( $this->instance_form_fields, City_Limit_Form::fields() );
			}

			/**
			 * Shipping Method Instance Form Fields Filter.
			 *
			 * Allow actors to modify the instance form fields shown on the admin
			 * settings screen.
			 *
			 * A return that is not an array is discarded and the fields built above
			 * are kept instead — WooCommerce hands `$instance_form_fields` to
			 * `array_map()` when rendering the settings screen, and a non-array
			 * value there is a fatal `TypeError`.
			 *
			 * @since 1.5.0
			 * @since 2.0.2 A non-array return is discarded; the pre-filter fields
			 *              are kept instead of trusting the return's type.
			 *
			 * @param array $instance_form_fields the instance form fields built above
			 * @param Shipping_Method $method Method instance
			 */
			$this->building_form_fields = true;

			try {
				$filtered_form_fields = apply_filters( 'woodev_shipping_method_' . $this->get_id() . '_form_fields', $this->instance_form_fields, $this );
			} finally {
				$this->building_form_fields = false;
			}

			if ( is_array( $filtered_form_fields ) ) {
				$this->instance_form_fields = $filtered_form_fields;
			}

			/*
			 * A filter callback is allowed to declare a feature, and that has to survive the
			 * assignment above.
			 *
			 * `add_support()` rebuilds the form when the feature shapes it. Called from INSIDE
			 * this filter it would re-enter here, build the control correctly — and then the
			 * outer pass would return from `apply_filters()` holding the array as it looked
			 * BEFORE the feature existed and assign that straight over the top. The feature
			 * would end up declared with no control: the #813 defect reached from the other
			 * side. So `add_support()` defers to this flag instead of rebuilding under us, and
			 * the pass that is actually in charge redoes itself once, here, after assigning.
			 *
			 * This terminates. The second pass runs with the feature already in `supports`, so
			 * a callback that declares it again is a no-op in `add_support()` and sets nothing
			 * pending; and only ten features shape the form at all, which bounds even a
			 * pathological callback that declares a different one each time.
			 */
			if ( $this->pending_form_rebuild ) {

				$this->pending_form_rebuild = false;

				$this->init_form_fields();
			}
		}

		/**
		 * Returns an array of form fields specific for this method.
		 *
		 * @since 1.5.0
		 * @return array of form fields
		 */
		abstract protected function get_method_form_fields(): array;

		/**
		 * The controls of the declared markup, free-shipping and rounding features.
		 *
		 * Keyed by the `OPTION_*` constants read through `static::`, so a carrier that redefined a key gets its own
		 * stored value in the control. The coupon switch is there only while the shop uses coupons.
		 *
		 * @since 2.0.19
		 *
		 * @return array<string, array<string, mixed>>
		 */
		private function get_price_feature_form_fields(): array {

			$fields = [];

			if ( $this->supports_markup() ) {

				$fields[ static::OPTION_MARKUP ] = [
					'title'       => __( 'Наценка', 'woodev-plugin-framework' ),
					'type'        => 'text',
					'default'     => '',
					'placeholder' => __( 'Например, 100 или 10%', 'woodev-plugin-framework' ),
					'desc_tip'    => __(
						'Фиксированная сумма или процент, которые добавляются к стоимости доставки. Оставьте поле пустым, если наценка не нужна.',
						'woodev-plugin-framework'
					),
				];

				$fields[ static::OPTION_MARKUP_BASE ] = [
					'title'    => __( 'База процента наценки', 'woodev-plugin-framework' ),
					'type'     => 'select',
					'class'    => 'wc-enhanced-select',
					'default'  => 'order',
					'options'  => [
						'order'    => __( 'Стоимость заказа', 'woodev-plugin-framework' ),
						'shipping' => __( 'Стоимость доставки', 'woodev-plugin-framework' ),
					],
					'desc_tip' => __( 'От какой суммы считается наценка, указанная в процентах.', 'woodev-plugin-framework' ),
				];
			}

			if ( $this->supports_free_shipping() ) {

				$fields[ static::OPTION_FREE_SHIPPING_FROM ] = [
					'title'       => __( 'Бесплатная доставка от', 'woodev-plugin-framework' ),
					'type'        => 'price',
					'default'     => '',
					'placeholder' => __( 'Например, 5000', 'woodev-plugin-framework' ),
					'desc_tip'    => __(
						'Если стоимость заказа больше этой суммы, доставка бесплатна. Оставьте поле пустым, если порог не нужен.',
						'woodev-plugin-framework'
					),
				];

				if ( self::coupons_enabled() ) {

					$fields[ static::OPTION_FREE_SHIPPING_BEFORE_DISCOUNT ] = [
						'title'    => __( 'Порог до скидки', 'woodev-plugin-framework' ),
						'type'     => 'checkbox',
						'label'    => __( 'Сравнивать с суммой до скидки по купону', 'woodev-plugin-framework' ),
						'default'  => 'no',
						'desc_tip' => __(
							'По умолчанию сумма для порога считается после вычета скидки по купону. Включите опцию, если порог нужно сравнивать с суммой товаров до скидки.',
							'woodev-plugin-framework'
						),
					];

					$fields[ static::OPTION_FREE_SHIPPING_COUPON ] = [
						'title'    => __( 'Купон на бесплатную доставку', 'woodev-plugin-framework' ),
						'type'     => 'checkbox',
						'label'    => __( 'Учитывать купоны на бесплатную доставку', 'woodev-plugin-framework' ),
						'default'  => 'no',
						'desc_tip' => __(
							'Если покупатель применил купон с бесплатной доставкой, этот способ доставки станет бесплатным.',
							'woodev-plugin-framework'
						),
					];
				}
			}

			if ( $this->supports_rounding() ) {

				$fields[ static::OPTION_ROUNDING ] = [
					'title'    => __( 'Округление цены', 'woodev-plugin-framework' ),
					'type'     => 'select',
					'class'    => 'wc-enhanced-select',
					'default'  => 'none',
					'options'  => [
						'none'  => __( 'Не округлять', 'woodev-plugin-framework' ),
						'ceil'  => __( 'В большую сторону', 'woodev-plugin-framework' ),
						'floor' => __( 'В меньшую сторону', 'woodev-plugin-framework' ),
						'round' => __( 'До ближайшего значения', 'woodev-plugin-framework' ),
					],
					'desc_tip' => __( 'Как округлять стоимость доставки, которую увидит покупатель.', 'woodev-plugin-framework' ),
				];

				$fields[ static::OPTION_ROUNDING_STEP ] = [
					'title'    => __( 'Шаг округления цены', 'woodev-plugin-framework' ),
					'type'     => 'select',
					'class'    => 'wc-enhanced-select',
					'default'  => '10',
					'options'  => [
						'10'    => __( 'До десятков', 'woodev-plugin-framework' ),
						'100'   => __( 'До сотен', 'woodev-plugin-framework' ),
						'round' => __( 'До целого числа', 'woodev-plugin-framework' ),
					],
					'desc_tip' => __( 'До какого значения округлять стоимость доставки.', 'woodev-plugin-framework' ),
				];
			}

			return $fields;
		}

		/**
		 * The controls of the declared order-amount-limits feature.
		 *
		 * @since 2.0.19
		 *
		 * @return array<string, array<string, mixed>>
		 */
		private function get_order_amount_limit_form_fields(): array {

			return [
				static::OPTION_MIN_ORDER_AMOUNT => [
					'title'       => __( 'Минимальная сумма заказа', 'woodev-plugin-framework' ),
					'type'        => 'price',
					'default'     => '',
					'placeholder' => __( 'Например, 1000', 'woodev-plugin-framework' ),
					'desc_tip'    => __(
						'Если сумма заказа меньше, этот способ доставки не показывается. Оставьте поле пустым, если ограничения нет.',
						'woodev-plugin-framework'
					),
				],
				static::OPTION_MAX_ORDER_AMOUNT => [
					'title'       => __( 'Максимальная сумма заказа', 'woodev-plugin-framework' ),
					'type'        => 'price',
					'default'     => '',
					'placeholder' => __( 'Например, 100000', 'woodev-plugin-framework' ),
					'desc_tip'    => __(
						'Если сумма заказа больше, этот способ доставки не показывается. Оставьте поле пустым, если ограничения нет.',
						'woodev-plugin-framework'
					),
				],
			];
		}

		/**
		 * The controls of the declared delivery-time feature.
		 *
		 * @since 2.0.19
		 *
		 * @return array<string, array<string, mixed>>
		 */
		private function get_delivery_time_form_fields(): array {

			return [
				static::OPTION_SHOW_DELIVERY_TIME  => [
					'title'    => __( 'Срок доставки', 'woodev-plugin-framework' ),
					'type'     => 'checkbox',
					'label'    => __( 'Показывать покупателю', 'woodev-plugin-framework' ),
					'default'  => 'yes',
					'desc_tip' => __( 'Срок доставки рассчитывает перевозчик. Если выключить, покупатель его не увидит.', 'woodev-plugin-framework' ),
				],
				static::OPTION_EXTRA_DELIVERY_DAYS => [
					'title'             => __( 'Добавочные дни доставки', 'woodev-plugin-framework' ),
					'type'              => 'number',
					'default'           => '',
					'placeholder'       => __( 'Например, 2', 'woodev-plugin-framework' ),
					'custom_attributes' => [
						'min'  => '0',
						'step' => '1',
					],
					'desc_tip'          => __(
						'Дни, которые добавляются к сроку доставки от перевозчика, например на сборку заказа. Оставьте поле пустым, если они не нужны.',
						'woodev-plugin-framework'
					),
				],
			];
		}

		/**
		 * Get the default shipping method title, which is configurable within the
		 * admin and displayed on checkout
		 *
		 * @since 1.5.0
		 * @return string shipping method title to show on checkout
		 */
		protected function get_default_title(): string {

			if ( $this->is_courier_shipping() ) {
				return esc_html__( 'Courier delivery', 'woodev-plugin-framework' );
			} elseif ( $this->is_pickup_shipping() ) {
				return esc_html__( 'Pickup delivery', 'woodev-plugin-framework' );
			} elseif ( $this->is_postal_shipping() ) {
				return esc_html__( 'Postal delivery', 'woodev-plugin-framework' );
			}

			return '';
		}

		/**
		 * Get the default shipping method description, which is configurable
		 * within the admin and displayed on checkout
		 *
		 * @since 1.5.0
		 * @return string shipping method description to show on checkout
		 */
		protected function get_default_description(): string {

			if ( $this->is_courier_shipping() ) {
				return esc_html__( 'Delivery by courier to customer address.', 'woodev-plugin-framework' );
			} elseif ( $this->is_pickup_shipping() ) {
				return esc_html__( 'Delivery to pickup point.', 'woodev-plugin-framework' );
			} elseif ( $this->is_postal_shipping() ) {
				return esc_html__( 'Delivery to postal office.', 'woodev-plugin-framework' );
			}

			return '';
		}

		/**
		 * Final calculate_shipping method - delegates to abstract calculate_rate()
		 *
		 * When the carrier API fails during rate calculation (any `Woodev_Plugin_Exception`,
		 * which covers `Woodev_API_Exception` and `Woodev_Packer_Exception`), the method is
		 * hidden — no rate is added, the exception never reaches the cart — the failure is
		 * logged, and the `woodev_shipping_method_rate_calculation_failed` action fires so a
		 * plugin can implement its own fallback. The framework builds no tariff fallback itself.
		 *
		 * @param array $package Package data
		 *
		 * @since 1.4.0
		 * @since 2.0.2 A carrier exception hides the method instead of reaching the cart, and fires
		 *              {@see 'woodev_shipping_method_rate_calculation_failed'}.
		 * @since 2.0.2 A method that declared {@see self::FEATURE_RATE_CACHE} has its successful rate cached
		 *              for a few minutes ({@see Shipping_Rate_Cache}, #958); a failure or an empty result
		 *              never is, and a method that did not declare it is never cached.
		 * @since 2.0.2 A plugin whose licence is not in force ({@see License_Gate}, #1270) yields NO rate — the
		 *              method is hidden, a store manager sees why through {@see self::report_hidden()}
		 *              (`license_inactive`), the buyer sees nothing.
		 */
		final public function calculate_shipping( $package = [] ): void {

			$this->begin_hidden_reason( $package );

			/**
			 * Shipping Method Before Calculate Shipping Action.
			 *
			 * Triggered before shipping calculation begins.
			 *
			 * @param array $package Package data
			 * @param Shipping_Method $method Method instance
			 */
			do_action( 'woodev_shipping_method_before_calculate_shipping', $package, $this );

			if ( ! $this->should_send_cart_api_request() ) {
				return;
			}

			// #1270: no signed licence in force → no rate. The buyer sees nothing new (the method is simply
			// not offered); a store manager is told why through report_hidden(). Before the rate cache and
			// the pre-calculate filter, so a cached rate cannot slip through.
			if ( ! License_Gate::is_in_force( $this->get_plugin() ) ) {
				$this->report_license_hidden();
				// A key with no signed claim yet (just updated, or the claim ran out) is refreshed in the background, not at the next weekly check.
				License_Gate::request_claim_refresh( $this->get_plugin() );

				return;
			}

			if ( ! $this->is_available_for_package( $package ) ) {
				return;
			}

			$this->before_calculate( $package );

			/**
			 * Shipping Method Pre-Calculate Rate Filter.
			 *
			 * Lets a cache layer short-circuit rate calculation by returning a
			 * previously stored rate for this package. Returning a non-null value
			 * skips the (potentially expensive, API-backed) calculate_rate() call;
			 * the resulting rate still passes through the
			 * `woodev_shipping_method_calculated_rate` filter below, where a cache
			 * can persist freshly computed rates.
			 *
			 * A return that is neither `null` nor a {@see Shipping_Rate} instance is
			 * discarded and treated as `null` — rate calculation proceeds normally
			 * rather than handing a malformed value to the code below, which is a
			 * fatal `Error` on a truthy non-`Shipping_Rate` return.
			 *
			 * @since 1.5.0
			 * @since 2.0.2 A return that is neither `null` nor a {@see Shipping_Rate}
			 *              is discarded instead of being trusted by truthiness.
			 *
			 * @param Shipping_Rate|null $rate Cached rate to use, or null to calculate normally
			 * @param array $package Package data
			 * @param Shipping_Method $method Method instance
			 */
			$pre_calculated_rate = apply_filters( 'woodev_shipping_method_pre_calculate_rate', null, $package, $this );

			$rate = $pre_calculated_rate instanceof Shipping_Rate ? $pre_calculated_rate : null;

			// A rate a pre-filter supplied is its owner's business; the framework cache only fronts the carrier
			// call, and only for a method that opted in (FEATURE_RATE_CACHE) — a method that did not never
			// touches a transient.
			$rate_cache = null === $rate && $this->supports_rate_cache() ? new Shipping_Rate_Cache() : null;

			if ( null !== $rate_cache ) {
				$rate = $rate_cache->get( $this, $package );
			}

			if ( null === $rate ) {
				try {
					$rate = $this->calculate_rate( $package );

					// Only a calculation that returned a rate is kept — a failure (below) and a «no rate» answer never are.
					if ( null !== $rate_cache && null !== $rate ) {
						$rate_cache->put( $this, $package, $rate );
					}
				} catch ( \Woodev_Plugin_Exception $exception ) {
					$rate = null;

					$this->handle_rate_calculation_failure( $exception, $package );
				}
			}

			/**
			 * Shipping Method Rate Filter.
			 *
			 * Allow actors to modify the calculated rate before it's added.
			 *
			 * A return that is neither `null` nor a {@see Shipping_Rate} instance is
			 * discarded and the pre-filter rate is kept, so a misbehaving actor
			 * degrades to "no rate added" (if the pre-filter rate was also null)
			 * rather than fatalling while a customer is calculating shipping.
			 *
			 * @since 2.0.2 A return that is neither `null` nor a {@see Shipping_Rate}
			 *              is discarded; the pre-filter rate is kept instead of
			 *              trusting the return by truthiness.
			 *
			 * @param Shipping_Rate|null $rate Calculated rate or null
			 * @param array $package Package data
			 * @param Shipping_Method $method Method instance
			 */
			$filtered_rate = apply_filters( 'woodev_shipping_method_calculated_rate', $rate, $package, $this );

			if ( null === $filtered_rate || $filtered_rate instanceof Shipping_Rate ) {
				$rate = $filtered_rate;
			}

			if ( $rate ) {

				$rate = $this->guard_rate_label( $rate );

				/**
				 * Shipping Method Before Add Rate Action.
				 *
				 * Triggered before a rate is added.
				 *
				 * @param Shipping_Rate $rate Rate object
				 * @param array $package Package data
				 * @param Shipping_Method $method Method instance
				 */
				do_action( 'woodev_shipping_method_before_add_rate', $rate, $package, $this );

				// Convert Shipping_Rate object to array for WC compatibility
				$this->add_rate( $rate->to_array() );

				$this->apply_rate_attributes( $rate );

				/**
				 * Shipping Method After Add Rate Action.
				 *
				 * Triggered after a rate is added.
				 *
				 * @param Shipping_Rate $rate Rate object
				 * @param array $package Package data
				 * @param Shipping_Method $method Method instance
				 */
				do_action( 'woodev_shipping_method_after_add_rate', $rate, $package, $this );
			}

			$this->after_calculate( $package, $rate );

			/**
			 * Shipping Method After Calculate Shipping Action.
			 *
			 * Triggered after shipping calculation completes.
			 *
			 * @param array $package Package data
			 * @param Shipping_Rate|null $rate Calculated rate or null
			 * @param Shipping_Method $method Method instance
			 */
			do_action( 'woodev_shipping_method_after_calculate_shipping', $package, $rate, $this );
		}

		/**
		 * Opens the reason slot of one calculation and drops what the previous one reported.
		 *
		 * At checkout the slot is the package/method identity in the manager's session; an admin calculation has
		 * no session and keeps its reason on the instance.
		 *
		 * @param array $package Package data.
		 * @return void
		 */
		private function begin_hidden_reason( array $package ): void {

			$this->calculation_hidden_reason_key = null;

			if ( $this->admin_rate_calculation ) {
				$this->calculation_hidden_reason_key = self::ADMIN_HIDDEN_REASON_KEY;

				return;
			}

			if ( null === self::hidden_reason_session() || ! current_user_can( 'manage_woocommerce' ) ) {
				return;
			}

			$key                                 = self::hidden_reason_key( $package, $this->hidden_reason_method_id() );
			$this->calculation_hidden_reason_key = $key;

			unset( self::$hidden_reasons[ $key ] );
			self::remove_persisted_hidden_reason( $key );
		}

		/**
		 * Prices `$package` on behalf of the admin order wizard and returns the rates this method
		 * offers for it (#965, spec `2026-09-27-710-create-edit-order-design.md` D2).
		 *
		 * The wizard's route runs in an admin REST request, where `WC()->session`, `WC()->cart` and
		 * `WC()->customer` are all null and {@see self::should_send_cart_api_request()} vetoes every
		 * carrier call — `calculate_shipping()` is `final` and that veto is private, so this is the
		 * one seam that lifts it. The lift is narrow: this instance, this call, restored in a
		 * `finally`. The method still goes through its own `calculate_shipping()` — availability,
		 * `woodev_shipping_method_*` hooks, the rate filters, label guard, rate attributes and the
		 * carrier-failure handling all run — so the rates, and their meta, are exactly the ones a
		 * checkout would get.
		 *
		 * `$record` is the destination location record. It is put in force on the plugin's
		 * {@see Location\Location_Service} for the call ({@see Location\Location_Service::with_explicit_record()}),
		 * so carrier rate code that reads the customer's location gets the destination instead of
		 * the ADMIN's own stored one (spec D2 «Mine 3»). `null` means «no destination record».
		 *
		 * Does not touch WooCommerce's per-package session rate cache: that lives in
		 * `WC_Shipping::calculate_shipping_for_package()`, which this never calls (it fatals without
		 * a session; spec D2 «Mine 2»).
		 *
		 * @since 2.0.2
		 *
		 * @param array                $package WooCommerce shipping package (`contents`, `destination`, …).
		 * @param Location_Record|null $record  Destination location record, or `null` for none.
		 *
		 * @return array<string, \WC_Shipping_Rate> Rates keyed by rate id; empty when the method is
		 *                                          unavailable for the package or the carrier failed.
		 */
		public function get_admin_rates_for_package( array $package, ?Location_Record $record = null ): array {

			$previous                     = $this->admin_rate_calculation;
			$this->admin_rate_calculation = true;
			$this->admin_hidden_reason    = null;

			try {
				return (array) $this->get_plugin()->get_location_service()->with_explicit_record(
					$record,
					function () use ( $package ): array {
						return (array) $this->get_rates_for_package( $package );
					}
				);
			} finally {
				$this->admin_rate_calculation = $previous;
			}
		}

		/**
		 * Why the last {@see self::get_admin_rates_for_package()} call gave no rate, for the admin order wizard.
		 *
		 * The reason is whatever {@see self::report_hidden()} was told during that call. As with the checkout hint,
		 * it is shown only while the plugin's «Логирование» is on ({@see self::is_hidden_reason_visible()}).
		 *
		 * @since 2.1.39
		 *
		 * @return array{title: string, message: string}|null `null` when nothing was reported or it may not be shown.
		 */
		public function get_admin_hidden_reason(): ?array {

			if ( null === $this->admin_hidden_reason || ! $this->get_plugin()->is_debug_enabled() ) {
				return null;
			}

			return [
				'title'   => $this->hidden_reason_title(),
				'message' => $this->admin_hidden_reason,
			];
		}

		/**
		 * Substitutes the method's own title for an empty rate label.
		 *
		 * `WC_Shipping_Method::add_rate()` returns early — silently — when the label is
		 * empty, which takes the method off the checkout with no fatal and no log line.
		 * An empty label is not a programming error worth throwing over on the shipping
		 * calculation path (#766): it is what a merchant produces by clearing the Title
		 * field. `get_title()` is a real value here since #768 gave the title a fallback,
		 * so the customer sees a named rate instead of no rate at all.
		 *
		 * ⚠ `get_title()` is `apply_filters( 'woocommerce_shipping_method_title', ... )`
		 * with no type guard of its own, so its return is a THIRD PARTY'S value on the
		 * checkout path. A non-string return is discarded and the rate is left as it was:
		 * casting it would fatal on an object, which is the failure this guard exists to
		 * prevent in the first place.
		 *
		 * @since 2.0.2
		 *
		 * @param Shipping_Rate $rate the calculated rate
		 *
		 * @return Shipping_Rate the same rate, or a copy carrying the method's title
		 */
		private function guard_rate_label( Shipping_Rate $rate ): Shipping_Rate {

			if ( '' !== trim( $rate->get_label() ) ) {
				return $rate;
			}

			$title = $this->get_title();

			if ( ! is_string( $title ) || '' === trim( $title ) ) {
				return $rate;
			}

			return $rate->with_label( $title );
		}

		/**
		 * Applies the rate attributes `add_rate()` does not accept.
		 *
		 * `add_rate()` sets id, method id, instance id, label, cost, taxes and tax status
		 * on the `WC_Shipping_Rate` it builds — and stops there. `description` and
		 * `delivery_time` exist on that object (WooCommerce 9.2.0+) and are published per
		 * rate by the Store API, so they can only be applied to the object afterwards.
		 *
		 * The rate's own value wins; the merchant's `description` option is the default
		 * beneath it, which is what finally gives that settings field an effect (#768).
		 *
		 * Both setters are probed with `method_exists()` rather than assumed: the
		 * framework supports WooCommerce from 7.0, where neither exists.
		 *
		 * @since 2.0.2
		 *
		 * @param Shipping_Rate $rate the rate just handed to {@see \WC_Shipping_Method::add_rate()}
		 */
		private function apply_rate_attributes( Shipping_Rate $rate ): void {

			$wc_rate = $this->rates[ $rate->get_id() ] ?? null;

			if ( ! $wc_rate instanceof \WC_Shipping_Rate ) {
				return;
			}

			$attributes = $rate->get_post_add_rate_attributes();

			$description = (string) ( $attributes['description'] ?? '' );

			if ( '' === $description ) {
				$description = (string) $this->get_option( 'description', '' );
			}

			if ( '' !== $description && method_exists( $wc_rate, 'set_description' ) ) {
				$wc_rate->set_description( $description );
			}

			$delivery_time = (string) ( $attributes['delivery_time'] ?? '' );

			if ( '' !== $delivery_time && method_exists( $wc_rate, 'set_delivery_time' ) ) {
				$wc_rate->set_delivery_time( $delivery_time );
			}
		}

		/**
		 * Calculates the shipping rate for the package.
		 *
		 * Template method: when this method opts into {@see self::FEATURE_BOX_PACKING},
		 * the cart contents are packed into parcels via {@see self::pack_package()} and
		 * the (nullable) result is handed to {@see self::rate_package()}. Methods that do
		 * not support box-packing receive a null packed result. This method is final
		 * so the packing wiring cannot be bypassed — implement {@see self::rate_package()}
		 * for carrier-specific rating, or hook {@see 'woodev_shipping_method_pre_calculate_rate'}
		 * to short-circuit (e.g. a cache layer).
		 *
		 * @since 1.4.0
		 * @since 2.0.0 Now a final template; carrier logic moved to {@see self::rate_package()}.
		 * @since 2.0.2 Runs under the `rates` request purpose (#954): every API call the rating
		 *              makes gets the short rates timeout. A rate call is never retried.
		 * @since 2.0.19 Applies the declared price features ({@see self::apply_price_features()}) and the
		 *               delivery days ({@see self::apply_delivery_days()}) to the carrier's rate, before the
		 *               box cost and the cost limits.
		 *
		 * @param array $package Package data.
		 * @return Shipping_Rate|null Shipping rate object, or null if no rate should be added.
		 */
		final protected function calculate_rate( array $package ): ?Shipping_Rate {

			// A customer is waiting for this answer, so every API call the rating makes gets the short «rates» timeout
			// (#954). The scope is reset in a `finally`: a failed rate call must not leave it behind for the next call.
			return \Woodev_API_Request_Purpose::run(
				\Woodev_API_Request_Purpose::RATES,
				function () use ( $package ): ?Shipping_Rate {

					// the framework's own checks read the shop-currency amounts; the carrier gets them only if it asked to
					$shop_package = $this->package_in_shop_currency( $package );
					$package      = $this->supports_shop_currency() ? $shop_package : $package;

					$packed = $this->supports_box_packing()
						? $this->pack_package( $package )
						: null;

					$this->active_hidden_reason_key = $this->calculation_hidden_reason_key;
					try {
						$rate = $this->rate_package( $package, $packed );
					} finally {
						$this->active_hidden_reason_key = null;
					}

					// the merchant's price features come first, on the carrier's own price: markup, free shipping,
					// rounding; then the declared delivery period gets its extra days
					if ( null !== $rate ) {
						$rate = $this->apply_price_features( $rate, $package, $shop_package );
						$rate = $this->apply_delivery_days( $rate );
					}

					// «free» is decided by the carrier or the free-shipping feature (a free-from threshold, a coupon), so it
					// is read from the rate BEFORE the box cost is added: a 0 rate with a 25 box surcharge is still free
					$carrier_free = null !== $rate && $this->supports_cost_limits() && self::rate_cost_total( $rate ) <= 0;

					if ( null !== $rate && null !== $packed ) {
						$extra = Packaging::get_cost( $packed, (array) ( $package['contents'] ?? [] ) );
						if ( $extra > 0 ) {
							$cost = $rate->get_cost();
							if ( is_array( $cost ) ) {
								$cost['woodev_packaging'] = ( $cost['woodev_packaging'] ?? 0 ) + $extra;
							} else {
								$cost = (float) $cost + $extra;
							}
							$rate = $rate->with_cost( $cost );
						}
					}

					// after everything that adds to the price: the limits bound what the customer pays, so they come after the fee (inside rate_package())
					// and the packaging cost; a rate the carrier made free is never raised to the minimum
					if ( null !== $rate && $this->supports_cost_limits() ) {
						$rate = $this->limit_rate_cost( $rate, $carrier_free );
					}

					if ( null !== $rate ) {
						$rate = self::round_rate_to_kopecks( $rate );
					}

					// the services the customer is quoted travel with the rate — and into the rate cache with it — so the
					// order line that comes out of this rate records what was quoted, whatever the settings say later (#1145)
					if ( null !== $rate && $this->supports_services() ) {
						$rate = $rate->with_meta_data( [ self::META_QUOTED_SERVICES => self::encode_quoted_services( $this->resolve_services_for_package( $package, $packed ) ) ] );
					}

					return $rate;
				}
			);
		}

		/**
		 * Reports why this method has no rate for the package currently being calculated.
		 * The supplied message is for a store manager; carrier exception text must not be passed here.
		 *
		 * The message is the REASON only — never the method's name. The framework records the instance
		 * title (what the buyer sees, {@see self::get_title()}) beside it, and the checkout hint groups
		 * the methods that share a reason into one line («Скрыты: А, Б — reason», #68).
		 *
		 * The reason is also written to the plugin's log (DEBUG level, once per reason code in a request, only
		 * while «Логирование» is on) — for every visitor, not only a store manager, so support can find out
		 * from the log why a method was hidden for a buyer (#1557).
		 *
		 * @since 2.0.2
		 * @since 2.1.39 A reason reported during {@see self::get_admin_rates_for_package()} reaches the admin
		 *               order wizard ({@see self::get_admin_hidden_reason()}, #1818).
		 * @param string               $reason_code Stable reason identifier.
		 * @param string               $message     Safe, plugin-supplied reason for the manager, without the method title.
		 * @param array<string, mixed> $context     Optional request-only context; never persisted or rendered to the customer.
		 * @return void
		 */
		public function report_hidden( string $reason_code, string $message, array $context = [] ): void {
			if ( '' === trim( $message ) ) {
				return;
			}

			$plugin      = $this->get_plugin();
			$reason_code = strtolower( (string) preg_replace( '/[^a-z0-9_\\-]/i', '', $reason_code ) );

			// Before the capability gate on purpose: the buyer is not a store manager, and the buyer's
			// checkout is exactly the one support needs to explain (#1557).
			$this->log_hidden_reason( $plugin, $reason_code, $message );

			// The admin calculation hands the reason to the wizard through {@see self::get_admin_hidden_reason()}.
			if ( $this->admin_rate_calculation ) {
				$this->admin_hidden_reason = $message;

				return;
			}

			if ( null === $this->active_hidden_reason_key || ! current_user_can( 'manage_woocommerce' ) ) {
				return;
			}

			self::register_hidden_reason_plugin( $plugin );

			self::$hidden_reasons[ $this->active_hidden_reason_key ] = [
				'package_hash' => explode( ':', $this->active_hidden_reason_key, 2 )[0],
				'reason_code' => $reason_code,
				'message'     => $message,
				'title'       => $this->hidden_reason_title(),
				'plugin_id'   => (string) $plugin->get_id(),
				'context'     => $context,
			];

			$session = self::hidden_reason_session();
			if ( null !== $session && method_exists( $session, 'get' ) && method_exists( $session, 'set' ) ) {
				$reasons = call_user_func( [ $session, 'get' ], self::HIDDEN_REASONS_SESSION_KEY, [] );
				$reasons = is_array( $reasons ) ? $reasons : [];
				$reason = self::$hidden_reasons[ $this->active_hidden_reason_key ];
				unset( $reason['context'] );
				$reasons[ $this->active_hidden_reason_key ] = $reason;
				call_user_func( [ $session, 'set' ], self::HIDDEN_REASONS_SESSION_KEY, $reasons );
			}
		}

		/**
		 * Writes the hidden reason to the plugin's log, once per plugin and reason code in a request.
		 *
		 * A cart is recalculated several times in one request (one call per package, per rate refresh), so the
		 * same reason would otherwise repeat. The line carries the title of the first method that reported it.
		 * It goes through {@see Shipping_Plugin::log_debug()}, so it is written only while «Логирование» is on.
		 *
		 * @since 2.0.23
		 *
		 * @param Shipping_Plugin $plugin      The plugin this method belongs to.
		 * @param string          $reason_code Sanitised reason identifier.
		 * @param string          $message     Safe, plugin-supplied reason, without the method title.
		 * @return void
		 */
		private function log_hidden_reason( Shipping_Plugin $plugin, string $reason_code, string $message ): void {
			$logged_key = $plugin->get_id() . ':' . $reason_code;

			if ( isset( self::$logged_hidden_reasons[ $logged_key ] ) ) {
				return;
			}

			self::$logged_hidden_reasons[ $logged_key ] = true;

			$plugin->log_debug(
				sprintf(
					'The shipping method "%s" is hidden (%s): %s',
					$this->hidden_reason_title(),
					$reason_code,
					$message
				)
			);
		}

		/**
		 * Makes a shipping plugin known to the hidden-method hint, so the hint can ask whether ITS debug mode is on.
		 *
		 * Called by {@see Shipping_Plugin::add_hooks()} for every shipping plugin, and by {@see self::report_hidden()}.
		 * A plugin that is not registered has its reasons kept out of the hint (fail closed).
		 *
		 * @since 2.0.2
		 * @param Shipping_Plugin $plugin The shipping plugin.
		 * @return void
		 */
		public static function register_hidden_reason_plugin( Shipping_Plugin $plugin ): void {
			self::$hidden_reason_plugins[ (string) $plugin->get_id() ] = $plugin;
		}

		/**
		 * Whether the admin hint may show this reason: only while the debug mode («Логирование», `enable_debug`)
		 * of the plugin that reported it is on (#68). Non-IT merchants see the hint on their own checkout and
		 * take it for a fault. The same switch gates the log line {@see self::report_hidden()} writes: at the
		 * DEBUG level, once per reason code in a request, and only while the debug mode is on.
		 *
		 * Each plugin answers for its own reasons, so two carriers on one checkout show theirs independently.
		 * An entry with no plugin id (persisted by an older version) or of an unknown plugin is not shown.
		 *
		 * @since 2.0.2
		 * @param array<string, mixed> $reason One entry of {@see self::get_hidden_reasons()}.
		 * @return bool
		 */
		public static function is_hidden_reason_visible( array $reason ): bool {
			$plugin_id = $reason['plugin_id'] ?? '';
			if ( ! is_string( $plugin_id ) || '' === $plugin_id || ! isset( self::$hidden_reason_plugins[ $plugin_id ] ) ) {
				return false;
			}

			return self::$hidden_reason_plugins[ $plugin_id ]->is_debug_enabled();
		}

		/**
		 * Returns reasons only for current shipping packages, pruning obsolete session entries.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 Each reason carries `title`, the instance title of the method that reported it ('' when unknown),
		 *              and `plugin_id`, the id of the plugin that reported it.
		 * @return array<string, array{package_hash: string, reason_code: string, message: string, title?: string, plugin_id?: string, context?: array}>
		 */
		public static function get_hidden_reasons(): array {
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				return [];
			}

			$woocommerce = $GLOBALS['woocommerce'] ?? null;
			$packages = is_object( $woocommerce ) && is_callable( [ $woocommerce, 'shipping' ] )
				? $woocommerce->shipping()->get_packages()
				: [];
			$hashes = array_map( [ self::class, 'hidden_reason_package_hash' ], $packages );
			$is_current = static function ( array $reason ) use ( $hashes ): bool {
				return isset( $reason['package_hash'] ) && in_array( $reason['package_hash'], $hashes, true );
			};
			$persisted = self::get_persisted_hidden_reasons();
			$current = array_filter( $persisted, $is_current );
			$session = self::hidden_reason_session();
			if ( $current !== $persisted && null !== $session && method_exists( $session, 'set' ) ) {
				call_user_func( [ $session, 'set' ], self::HIDDEN_REASONS_SESSION_KEY, $current );
			}
			self::$hidden_reasons = array_filter( self::$hidden_reasons, $is_current );
			return array_merge( $current, self::$hidden_reasons );
		}

		/**
		 * Removes a prior explanation when WooCommerce starts recalculating its package rates.
		 *
		 * @param string $key Package/method identity.
		 * @return void
		 */
		private static function remove_persisted_hidden_reason( string $key ): void {
			$session = self::hidden_reason_session();
			if ( null === $session ) {
				return;
			}

			if ( ! method_exists( $session, 'get' ) || ! method_exists( $session, 'set' ) ) {
				return;
			}
			$reasons = call_user_func( [ $session, 'get' ], self::HIDDEN_REASONS_SESSION_KEY, [] );
			if ( ! is_array( $reasons ) || ! isset( $reasons[ $key ] ) ) {
				return;
			}

			unset( $reasons[ $key ] );
			call_user_func( [ $session, 'set' ], self::HIDDEN_REASONS_SESSION_KEY, $reasons );
		}

		/**
		 * @return array<string, array{package_hash: string, reason_code: string, message: string, title?: string, context?: array}>
		 */
		private static function get_persisted_hidden_reasons(): array {
			$session = self::hidden_reason_session();
			if ( null === $session ) {
				return [];
			}

			if ( ! method_exists( $session, 'get' ) ) {
				return [];
			}
			$reasons = call_user_func( [ $session, 'get' ], self::HIDDEN_REASONS_SESSION_KEY, [] );
			return is_array( $reasons ) ? $reasons : [];
		}

		/**
		 * @return object|null
		 */
		private static function hidden_reason_session(): ?object {
			$woocommerce = $GLOBALS['woocommerce'] ?? null;
			return is_object( $woocommerce ) && isset( $woocommerce->session ) && is_object( $woocommerce->session )
				? $woocommerce->session
				: null;
		}

		/**
		 * Builds a package/method identity shared by reporting and rendering across session-cached rates.
		 *
		 * @param array  $package   Package data.
		 * @param string $method_id Shipping method instance id.
		 * @return string
		 */
		private static function hidden_reason_key( array $package, string $method_id ): string {
			return self::hidden_reason_package_hash( $package ) . ':' . $method_id;
		}

		/**
		 * Matches WC_Shipping's private cache hash, including its WC 11 ignored-field filter.
		 * The rates accumulated by earlier methods must never change the package identity.
		 *
		 * @param array $package Package data before or after rate calculation.
		 * @return string
		 */
		private static function hidden_reason_package_hash( array $package ): string {
			$package['rates'] = [];
			if ( version_compare( (string) \Woodev_Plugin_Compatibility::get_wc_version(), '11.0.0', '>=' ) ) {
				$ignored_fields = apply_filters(
					'woocommerce_shipping_package_hash_ignored_fields',
					[ 'subtotal', 'total', 'package_id', 'package_name', 'rates', 'package_index' ],
					$package
				);
				foreach ( array_unique( array_filter( (array) $ignored_fields, 'is_string' ) ) as $field ) {
					unset( $package[ $field ] );
				}
			}
			foreach ( (array) ( $package['contents'] ?? [] ) as $item_id => $item ) {
				unset( $package['contents'][ $item_id ]['data'] );
			}
			return 'wc_ship_' . md5( wp_json_encode( $package ) . \WC_Cache_Helper::get_transient_version( 'shipping' ) );
		}

		/**
		 * The title the shop gave this instance — the one the buyer sees — for the manager's hint.
		 *
		 * `get_title()` runs a third party's filter, so a non-string return is discarded.
		 *
		 * @return string
		 */
		private function hidden_reason_title(): string {
			$title = $this->get_title();

			return is_string( $title ) ? trim( $title ) : '';
		}

		/**
		 * Reads the WC method instance identity, with a class-level fallback for direct unit-test calls.
		 *
		 * @return string
		 */
		private function hidden_reason_method_id(): string {
			$method_id = isset( $this->id ) ? $this->get_id() : static::get_method_id();
			return isset( $this->instance_id ) ? $method_id . ':' . (string) $this->instance_id : $method_id;
		}

		/**
		 * Produces the shipping rate for a package.
		 *
		 * Implemented by concrete shipping methods. When this method supports
		 * {@see self::FEATURE_BOX_PACKING} and the cart has physical contents, $packed
		 * carries the parcels produced by the configured packing algorithm; the carrier
		 * decides how to quote them (typically one multi-place request, not a sum of
		 * per-parcel prices). $packed is null when this method does not support
		 * box-packing, there is nothing physical to pack (e.g. a virtual-only cart),
		 * or the WooCommerce-aware packer is unavailable; rate without dimensional
		 * data in that case.
		 *
		 * CURRENCY: while the buyer pays in another currency the package carries the buyer's amounts, unless the method
		 * declared {@see self::FEATURE_SHOP_CURRENCY}; then it carries shop-currency ones and the cost must be quoted
		 * in the shop currency.
		 *
		 * @since 2.0.0
		 * @since 2.1.40 A method that declared {@see self::FEATURE_SHOP_CURRENCY} receives shop-currency amounts.
		 *
		 * @param array                      $package Package data.
		 * @param \Woodev_Packer_Result|null $packed  Packed parcels, or null (see above).
		 * @return Shipping_Rate|null Shipping rate object, or null if no rate should be added.
		 */
		abstract protected function rate_package( array $package, ?\Woodev_Packer_Result $packed ): ?Shipping_Rate;

		/**
		 * Check if method is available for package.
		 *
		 * @param array $package Package data
		 *
		 * @return bool
		 * @since 1.4.0
		 */
		protected function is_available_for_package( array $package ): bool {

			$is_available = true;

			if ( $this->get_plugin()->get_accepted_countries() ) {

				$country_code = Shipping_Helper::get_package_country( $package );

				if ( ! empty( $country_code ) && ! in_array( $country_code, $this->get_plugin()->get_accepted_countries() ) ) {

					$is_available = false;

					$this->get_plugin()->log_debug(
						sprintf( 'The shipping method %s is not available for country %s', $this->get_title(), $country_code ),
						sprintf( '%s_%s', $this->get_plugin()->get_id(), $this->get_id() )
					);
				}
			}

			if ( $this->supports_shipping_classes() && ! $this->has_only_selected_shipping_class( $package ) ) {

				$is_available = false;

				$this->get_plugin()->log_debug(
					sprintf( 'Shipping cost calculation for the "%s" method was stopped because the cart contains items that do not match the selected shipping class.', $this->get_title() ),
					sprintf( '%s_%s', $this->get_plugin()->get_id(), $this->get_id() )
				);
			}

			// A method with no limit set (the common case) never touches the location layer.
			if ( $is_available && $this->supports_city_limit() && City_Limit::MODE_OFF !== City_Limit::normalize_mode( $this->get_option( City_Limit::OPTION_MODE, '' ) ) ) {

				$is_available = City_Limit::permits(
					$this->get_option( City_Limit::OPTION_MODE, '' ),
					$this->get_option( City_Limit::OPTION_CITIES, '' ),
					$this->get_plugin()->get_location_service(),
					Shipping_Helper::get_package_country( $package ),
					City_Limit::zone_scope( (int) $this->instance_id )
				);

				if ( ! $is_available ) {

					$this->get_plugin()->log_debug(
						sprintf( 'The shipping method %s is not available in the customer\'s city (city limit).', $this->get_title() ),
						sprintf( '%s_%s', $this->get_plugin()->get_id(), $this->get_id() )
					);
				}
			}

			// Before the rate cache, the packing and any carrier call: an order outside the limits never reaches them.
			if ( $is_available && $this->supports_order_amount_limits() && ! $this->order_amount_within_limits( $package ) ) {

				$is_available = false;

				$this->get_plugin()->log_debug(
					sprintf( 'The shipping method %s is not available for this order amount (order amount limits).', $this->get_title() ),
					sprintf( '%s_%s', $this->get_plugin()->get_id(), $this->get_id() )
				);

				$this->report_order_amount_hidden();
			}

			/**
			 * Shipping Method Is Available Filter.
			 *
			 * Allow actors to modify method availability for a package.
			 *
			 * A return that is not a `bool` is discarded and the pre-filter
			 * availability is kept instead — this method's `bool` return type
			 * makes any other return a fatal `TypeError` while a customer is at
			 * checkout.
			 *
			 * @since 1.5.0
			 * @since 2.0.2 A non-`bool` return is discarded; the pre-filter
			 *              availability is kept instead of trusting the return's
			 *              type.
			 *
			 * @param bool $is_available Whether method is available
			 * @param array $package Package data
			 * @param Shipping_Method $method Method instance
			 */
			$filtered_is_available = apply_filters( 'woodev_shipping_' . $this->id . '_is_available', $is_available, $package, $this );

			return is_bool( $filtered_is_available ) ? $filtered_is_available : $is_available;
		}

		/**
		 * Hook called before calculate_rate().
		 *
		 * @param array $package Package data
		 *
		 * @since 1.4.0
		 */
		protected function before_calculate( array $package ): void {
		}

		/**
		 * Hook called after calculate_rate().
		 *
		 * @param array              $package Package data
		 * @param Shipping_Rate|null $rate Calculated rate or null
		 *
		 * @since 1.4.0
		 */
		protected function after_calculate( array $package, ?Shipping_Rate $rate ): void {
		}

		/**
		 * Packs the package contents into parcels using the configured algorithm.
		 *
		 * Converts the WooCommerce package's cart contents into packer input
		 * items via {@see \Woodev_WC_Packer_Dispatcher::from_cart_items()} and
		 * runs the algorithm selected in this method's settings (falling back to
		 * the virtual minimal box). Returns null when there is nothing physical
		 * to pack or the WooCommerce-aware dispatcher is unavailable, so callers
		 * can skip dimensional rate logic without catching exceptions.
		 *
		 * This is the seam a carrier overrides to customize parcels: both the rate and
		 * {@see self::pack_order()} go through it.
		 *
		 * @since 2.0.0
		 *
		 * @param array $package WooCommerce shipping package (expects a 'contents' array of cart items).
		 * @return \Woodev_Packer_Result|null packed result, or null when nothing is packable
		 */
		protected function pack_package( array $package ): ?\Woodev_Packer_Result {

			if ( ! class_exists( '\\Woodev_WC_Packer_Dispatcher' ) ) {
				return null;
			}

			$contents = isset( $package['contents'] ) && is_array( $package['contents'] ) ? $package['contents'] : [];

			$items = \Woodev_WC_Packer_Dispatcher::from_cart_items( $contents );

			if ( [] === $items ) {
				return null;
			}

			$algorithm = $this->get_packing_algorithm();
			if ( \Woodev_Packer_Dispatcher::ALGORITHM_BOXES !== $algorithm ) {
				return \Woodev_WC_Packer_Dispatcher::pack( $algorithm, $items );
			}
			$boxes = array_merge( \Woodev_WC_Packer_Dispatcher::get_store_boxes(), Packaging::to_boxes( $this->get_plugin()->get_packaging_settings()->get_boxes() ) );
			return \Woodev_WC_Packer_Dispatcher::pack( $algorithm, $items, $boxes, $this->get_unpacked_algorithm() );
		}

		/**
		 * Packs an ORDER into parcels with the same packer the rate was calculated with.
		 *
		 * The packing of a carrier order is recomputed at export, not stored at checkout (#948): the
		 * order is turned into a WooCommerce-shaped package (see
		 * {@see \Woodev_WC_Packer_Dispatcher::order_to_cart_contents()} — lines that need no shipping,
		 * deleted products and fully refunded lines are left out as a cart leaves them out, refunded
		 * units are not counted) and handed to {@see self::pack_package()}, the very seam the rate
		 * packs through. The algorithm, the default dimensions (#955) and any carrier override of
		 * `pack_package()` therefore apply to the export exactly as to the rate. As at rate time, a
		 * method that has not opted into {@see self::FEATURE_BOX_PACKING} gets null.
		 *
		 * Call path from an export: find the order's shipping line with
		 * {@see Shipping_Helper::get_order_shipping_item()}, resolve the instance with
		 * `\WC_Shipping_Zones::get_shipping_method( $line->get_instance_id() )` (false when the zone no
		 * longer has it) and call this on the result. The handler cannot do that for a plugin — it does
		 * not know which of the order's lines is the plugin's — so the plugin's own export code does.
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order $order the order about to be exported
		 * @return \Woodev_Packer_Result|null packed result, or null when nothing is packable or packing is not supported
		 */
		public function pack_order( \WC_Order $order ): ?\Woodev_Packer_Result {

			if ( ! $this->supports_box_packing() || ! class_exists( '\\Woodev_WC_Packer_Dispatcher' ) ) {
				return null;
			}

			return $this->pack_package( $this->build_order_package( $order ) );
		}

		/**
		 * Builds the WooCommerce-shaped shipping package of an order.
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order $order the order about to be exported
		 * @return array<string, mixed> package: `contents` of the order's shippable lines, the order's shipping `destination`
		 */
		private function build_order_package( \WC_Order $order ): array {

			return [
				'contents'    => \Woodev_WC_Packer_Dispatcher::order_to_cart_contents( $order ),
				'destination' => [
					'country'   => (string) $order->get_shipping_country(),
					'state'     => (string) $order->get_shipping_state(),
					'postcode'  => (string) $order->get_shipping_postcode(),
					'city'      => (string) $order->get_shipping_city(),
					'address'   => (string) $order->get_shipping_address_1(),
					'address_1' => (string) $order->get_shipping_address_1(),
					'address_2' => (string) $order->get_shipping_address_2(),
				],
			];
		}

		/**
		 * Gets the packing algorithm configured for this method.
		 *
		 * Falls back to the virtual minimal box when the stored value is not a
		 * registered algorithm, so an out-of-range option can never reach the
		 * dispatcher (which would otherwise throw).
		 *
		 * @since 2.0.0
		 *
		 * @return string one of the \Woodev_Packer_Dispatcher::ALGORITHM_* constants
		 */
		protected function get_packing_algorithm(): string {

			$algorithm = (string) $this->get_option( 'packing_algorithm', 'default' );
			if ( '' === $algorithm || 'default' === $algorithm ) {
				$algorithm = $this->get_plugin()->get_packaging_settings()->get_default_algorithm( 'packing_algorithm' );
			}

			// a stored `single` (retired, #1212) packs as `virtual`
			$algorithm = \Woodev_Packer_Dispatcher::normalize_stored_algorithm( $algorithm );

			return array_key_exists( $algorithm, \Woodev_Packer_Dispatcher::get_algorithms() )
				? $algorithm
				: \Woodev_Packer_Dispatcher::ALGORITHM_VIRTUAL;
		}

		/**
		 * Effective handling for items fitting no enabled box.
		 *
		 * @since 2.0.2
		 * @return string
		 */
		protected function get_unpacked_algorithm(): string {
			$value = (string) $this->get_option( 'unpacked_algorithm', 'default' );
			if ( '' === $value || 'default' === $value ) {
				$value = $this->get_plugin()->get_packaging_settings()->get_default_algorithm( 'unpacked_algorithm' );
			}
			// the retired `single` (#1212) is read as `virtual`: leftovers together go into one virtual box
			return \Woodev_Packer_Dispatcher::ALGORITHM_VIRTUAL === \Woodev_Packer_Dispatcher::normalize_stored_algorithm( $value )
				? \Woodev_Packer_Dispatcher::ALGORITHM_VIRTUAL
				: \Woodev_Packer_Dispatcher::ALGORITHM_SEPARATELY;
		}

		/**
		 * Reads an instance option; a stored `single` in the two packing choices comes back as `virtual`.
		 *
		 * `single` (#1212) is no longer one of the select's options, so the settings screen — which renders
		 * whatever this returns as the current value — would otherwise land on an unknown value and show the
		 * first option. The stored row is left alone until the merchant saves the screen.
		 *
		 * @since 2.0.2
		 *
		 * @param string $key         option key.
		 * @param mixed  $empty_value value returned when the option is not set.
		 * @return mixed
		 */
		public function get_option( $key, $empty_value = null ) {
			$value = parent::get_option( $key, $empty_value );

			if ( in_array( $key, [ 'packing_algorithm', 'unpacked_algorithm' ], true ) && is_string( $value ) ) {
				return \Woodev_Packer_Dispatcher::normalize_stored_algorithm( $value );
			}

			return $value;
		}

		/**
		 * The instance form fields, with each `show_if` declaration turned into the data attribute
		 * `instance-field-conditions.js` reads ({@see Instance_Field_Conditions}).
		 *
		 * @since 2.0.2
		 * @return array<string,array<string,mixed>>
		 */
		public function get_instance_form_fields() {
			return Instance_Field_Conditions::apply( (array) parent::get_instance_form_fields(), [ $this, 'get_field_key' ] );
		}

		/**
		 * When the «unpacked items» control is shown: only when boxes decide the packing. «As in the
		 * plugin's settings» (or an empty value) defers to the carrier default, so it counts as boxes
		 * exactly when that default is boxes.
		 *
		 * @since 2.0.2
		 * @return array<string,mixed>
		 */
		protected function get_leftovers_show_if(): array {
			$modes = [ 'boxes' ];
			if ( 'boxes' === $this->get_plugin()->get_packaging_settings()->get_default_algorithm( 'packing_algorithm' ) ) {
				$modes = [ 'boxes', 'default', '' ];
			}
			return [
				'setting'  => 'packing_algorithm',
				'operator' => 'in',
				'value'    => $modes,
			];
		}

		/**
		 * Fills the `fee_payments` control with the store's enabled payment gateways when it is rendered.
		 *
		 * Done at render time, not when the form is built: the form is built on every request that
		 * constructs the method, and loading every gateway there would be paid by the storefront for
		 * a control only the settings screen shows. A gateway that is already chosen stays in the list
		 * even if it has since been switched off, so saving the screen does not drop it silently.
		 *
		 * @since 2.0.2
		 *
		 * Exactly WooCommerce's signature — `( $key, $data )`, no return type, no default: a carrier that
		 * overrides this method copying WooCommerce's signature must stay compatible. A default on `$data`
		 * made the CDEK override `( $key, $data ): string` a fatal (s159); a return type would do the same to
		 * the untyped v1 carrier overrides counted by the signature probe (#767).
		 *
		 * @param string $key  field key.
		 * @param array  $data field definition.
		 * @return string
		 */
		public function generate_multiselect_html( $key, $data ) {

			if ( Fee_Payments::OPTION_KEY === $key ) {
				$data['options'] = Fee_Payments::gateway_options( $this->get_fee_payments() );
			}

			return parent::generate_multiselect_html( $key, $data );
		}

		/**
		 * Gets the plugin instance that owns this shipping method.
		 *
		 * @since 1.5.0
		 *
		 * @return Shipping_Plugin
		 */
		abstract protected function get_plugin(): Shipping_Plugin;

		/**
		 * Gets the order meta prefixed used for the *_order_meta() methods
		 *
		 * Defaults to `_wc_{gateway_id}_`
		 *
		 * @since 2.0.2
		 *
		 * @return string
		 */
		public function get_order_meta_prefix(): string {
			return sprintf( '_woodev_%s_', $this->get_id() );
		}

		/**
		 * Gets the method ID (for compatibility with WC_Shipping_Method).
		 *
		 * @return string
		 * @since 1.4.0
		 */
		public function get_id(): string {
			return $this->id;
		}

		/**
		 * Returns the shipping method id with dashes in place of underscores, and
		 * appropriate for use in frontend element names, classes and ids
		 *
		 * @since 1.5.0
		 * @return string shipping method id with dashes in place of underscores
		 */
		public function get_id_dasherized(): string {
			return str_replace( '_', '-', $this->get_id() );
		}

		public function get_id_underscored() {
			return str_replace( '-', '_', $this->get_id() );
		}

		public function is_courier_shipping(): bool {
			return $this->get_delivery_type() === self::TYPE_COURIER;
		}

		public function is_pickup_shipping(): bool {
			return $this->get_delivery_type() === self::TYPE_PICKUP;
		}

		public function is_postal_shipping(): bool {
			return $this->get_delivery_type() === self::TYPE_POSTAL;
		}

		/**
		 * Gets this method's pickup-point source, if it is a pickup method.
		 *
		 * Accessor seam: lets shared subsystems — the pickup REST controller (forthcoming) —
		 * reach a method's normalizing {@see Point_Source} without knowing the concrete
		 * method class. The base method has no source and returns null; a pickup method
		 * overrides this to expose its {@see Point_Source}.
		 *
		 * @since 1.5.0
		 *
		 * @return Point_Source|null the pickup-point source, or null for non-pickup methods
		 */
		public function get_pickup_point_source(): ?Point_Source {
			return null;
		}

		/**
		 * Determines whether a cart API request should be sent based on the current context.
		 *
		 * This method evaluates the execution environment and vetoes the carrier call on a wp-admin
		 * screen, during a REST API call, or via XML-RPC — with one exception: a Store API request
		 * (`/wc/store/…`, what the block cart and checkout use to price shipping) is the customer's
		 * own cart calculation and must get rates, exactly like a classic checkout.
		 *
		 * `admin-ajax.php` is not a wp-admin screen although `is_admin()` is true there: themes add to
		 * the cart and refresh the totals through it from the storefront. A veto there returns no rate
		 * and WooCommerce keeps that empty list in the session until the package changes (#2229).
		 *
		 * @since 2.0.2 A Store API request is no longer vetoed by the REST guard.
		 * @since 2.0.2 The admin order wizard's rate calculator ({@see self::get_admin_rates_for_package()})
		 *              is not vetoed either — for the duration of its own call on this instance only (#965).
		 * @since 2.1.41 An AJAX request is no longer vetoed by the admin guard (#2229).
		 *
		 * @return bool True if a cart API request should be sent, false otherwise.
		 */
		private function should_send_cart_api_request(): bool {

			if ( $this->admin_rate_calculation ) {
				return true;
			}

			$is_admin_screen = is_admin() && ! wp_doing_ajax();

			if ( defined( 'XMLRPC_REQUEST' ) || ( $is_admin_screen && did_action( 'woocommerce_cart_loaded_from_session' ) ) ) {
				return false;
			}

			if ( defined( 'REST_REQUEST' ) || defined( 'REST_API_REQUEST' ) ) {
				return $this->is_store_api_request();
			}

			return true;
		}

		/**
		 * Whether the current request is a WooCommerce Store API request.
		 *
		 * Prefers WooCommerce's own detection. `WC()->is_store_api_request()` only exists from
		 * WooCommerce 9.0, so on the older versions this framework still supports (7.0+) the fallback
		 * mirrors what WooCommerce itself does, for both permalink structures: the request path
		 * against `rest_get_url_prefix()` + `/wc/store/` (pretty permalinks, `/wp-json/wc/store/v1/…`)
		 * and the `rest_route` parameter (plain permalinks, `?rest_route=/wc/store/v1/…`, or the
		 * route WordPress itself dispatched).
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		private function is_store_api_request(): bool {

			$woocommerce = function_exists( 'WC' ) ? WC() : null;

			if ( is_object( $woocommerce ) && method_exists( $woocommerce, 'is_store_api_request' ) ) {
				return (bool) $woocommerce->is_store_api_request();
			}

			// Pretty permalinks: match the path only (the leading slash anchors the prefix), so a query
			// argument that merely looks like a Store API URL is not mistaken for one.
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$request_uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
			$path        = '' !== $request_uri ? wp_parse_url( '/' . ltrim( $request_uri, '/' ), PHP_URL_PATH ) : null;

			if ( is_string( $path ) && false !== strpos( $path, '/' . trailingslashit( rest_get_url_prefix() ) . 'wc/store/' ) ) {
				return true;
			}

			// Plain permalinks: the route travels as a parameter. WordPress copies it into query_vars for
			// both structures, so that is checked too.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reading the route only, no state change.
			$routes = [ $GLOBALS['wp']->query_vars['rest_route'] ?? '', $_GET['rest_route'] ?? '' ];

			foreach ( $routes as $route ) {
				if ( is_string( $route ) && 0 === strpos( '/' . ltrim( rawurldecode( wp_unslash( $route ) ), '/' ), '/wc/store/' ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Hides the method after the carrier failed during rate calculation: logs the failure and fires
		 * the failure action. No rate is added and nothing reaches the cart.
		 *
		 * The exception text is foreign (the carrier's own wording, possibly with a request URL or a
		 * credential) — it goes to the log only, redacted, and is never rendered on any screen.
		 *
		 * @since 2.0.2
		 *
		 * @param \Woodev_Plugin_Exception $exception The failure thrown by the carrier API or the packer.
		 * @param array                    $package   Package data.
		 * @return void
		 */
		private function handle_rate_calculation_failure( \Woodev_Plugin_Exception $exception, array $package ): void {

			$key = $this->calculation_hidden_reason_key;
			// A plugin that reported its own reason before rethrowing keeps it.
			if ( null !== $key && ! isset( self::$hidden_reasons[ $key ] ) && null === $this->admin_hidden_reason ) {
				$this->active_hidden_reason_key = $key;
				$this->report_hidden(
					'rate_calculation_failed',
					__( 'не удалось рассчитать стоимость доставки. Попробуйте позже или проверьте настройки службы доставки.', 'woodev-plugin-framework' )
				);
				$this->active_hidden_reason_key = null;
			}

			$this->get_plugin()->log_error(
				sprintf(
					'Rate calculation failed for the "%s" method, the method is hidden (%s): %s',
					$this->get_title(),
					get_class( $exception ),
					\Woodev_API_Base::redact_secret_log_text( $exception->getMessage(), [], true )
				),
				sprintf( '%s_%s', $this->get_plugin()->get_id(), $this->get_id() )
			);

			/**
			 * Shipping Method Rate Calculation Failed Action.
			 *
			 * Fires when the carrier API (or the packer) throws while a rate is being calculated. The
			 * method has already been hidden for this package — no rate is added and the exception is
			 * not rethrown — so a plugin or site owner can hook this to implement its own fallback
			 * (for example, adding a flat rate). The framework builds no tariff fallback of its own.
			 *
			 * Do not render `$exception->getMessage()` on a screen: it is the carrier's own text.
			 *
			 * @since 2.0.2
			 *
			 * @param \Woodev_Plugin_Exception $exception The thrown exception.
			 * @param array                    $package   Package data.
			 * @param Shipping_Method          $method    Method instance.
			 */
			do_action( 'woodev_shipping_method_rate_calculation_failed', $exception, $package, $this );
		}

		/**
		 * Tells a store manager why the method gave no rate: the plugin's licence is not in force (#1270).
		 *
		 * The buyer is told nothing. Nothing is logged either — this runs on every rate calculation, and the
		 * licence notice on the settings and orders pages is the standing message.
		 *
		 * @since 2.0.2
		 *
		 * @return void
		 */
		private function report_license_hidden(): void {

			$key = $this->calculation_hidden_reason_key;

			if ( null === $key ) {
				return;
			}

			$this->active_hidden_reason_key = $key;
			$this->report_hidden( 'license_inactive', License_Gate::hidden_reason() );
			$this->active_hidden_reason_key = null;
		}

		/**
		 * Tells a store manager why the method gives no rate for an order outside its amount limits.
		 *
		 * The buyer is told nothing; the method is simply not offered. The reason is the merchant's own limit, so it is
		 * safe to show, and it is reported before the rate cache, the packing and any carrier call.
		 *
		 * @since 2.0.19
		 *
		 * @return void
		 */
		private function report_order_amount_hidden(): void {

			$key = $this->calculation_hidden_reason_key;

			if ( null === $key ) {
				return;
			}

			$min = $this->get_min_order_amount();
			$max = $this->get_max_order_amount();

			if ( $min > 0 && $max > 0 ) {
				$message = sprintf( __( 'сумма заказа вне ограничений метода (от %1$s до %2$s)', 'woodev-plugin-framework' ), $min, $max );
			} elseif ( $min > 0 ) {
				$message = sprintf( __( 'сумма заказа ниже минимума метода (от %s)', 'woodev-plugin-framework' ), $min );
			} else {
				$message = sprintf( __( 'сумма заказа выше максимума метода (до %s)', 'woodev-plugin-framework' ), $max );
			}

			$this->active_hidden_reason_key = $key;
			$this->report_hidden( 'order_amount', $message );
			$this->active_hidden_reason_key = null;
		}

		protected function get_shipping_classes_options(): array {

			$shipping_classes = WC()->shipping()->get_shipping_classes();

			$options = [
				self::SHIPPING_CLASS_ANY  => __( 'Any shipping class', 'woodev-plugin-framework' ),
				self::SHIPPING_CLASS_NONE => __( 'No shipping class', 'woodev-plugin-framework' ),
			];

			if ( ! empty( $shipping_classes ) ) {
				$options += wp_list_pluck( $shipping_classes, 'name', 'term_id' );
			}

			return $options;
		}

		protected function has_only_selected_shipping_class( $package ): bool {

			$shipping_class_id = $this->get_option( 'shipping_class_id', self::SHIPPING_CLASS_ANY );

			if ( self::SHIPPING_CLASS_ANY === $shipping_class_id ) {
				return true;
			}

			foreach ( $package['contents'] as $values ) {
				/** @var \WC_Product $product */
				$product = $values['data'];
				$qty     = $values['quantity'];

				if ( $qty > 0 && $product->needs_shipping() ) {

					$product_class_id = absint( $product->get_shipping_class_id() );

					if ( $shipping_class_id === self::SHIPPING_CLASS_NONE && $product_class_id !== 0 ) {
						return false;
					} elseif ( $product_class_id !== (int) $shipping_class_id ) {
						return false;
					}
				}
			}

			return true;
		}

		/**
		 * Determines whether this method combines package contents into parcels before rating.
		 *
		 * Named predicate over {@see self::FEATURE_BOX_PACKING}: one point of change and a
		 * self-documenting capability surface (the convention from Woodev_Payment_Gateway's
		 * supports_*() wrappers).
		 *
		 * @since 2.0.0
		 *
		 * @return bool
		 */
		public function supports_box_packing(): bool {
			return $this->supports( self::FEATURE_BOX_PACKING );
		}

		/**
		 * Determines whether this method is gated by a configured WooCommerce shipping class.
		 *
		 * Named predicate over {@see self::FEATURE_SHIPPING_CLASSES}.
		 *
		 * @since 2.0.0
		 *
		 * @return bool
		 */
		public function supports_shipping_classes(): bool {
			return $this->supports( self::FEATURE_SHIPPING_CLASSES );
		}

		/**
		 * Determines whether this method opted in to the rate cache.
		 *
		 * Named predicate over {@see self::FEATURE_RATE_CACHE}. Declare it with `add_support()` only
		 * once {@see self::get_rate_cache_context()} covers every input the rate depends on.
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		public function supports_rate_cache(): bool {
			return $this->supports( self::FEATURE_RATE_CACHE );
		}

		/**
		 * Determines whether this method's price depends on the specific payment gateway.
		 *
		 * Named predicate over {@see self::FEATURE_GATEWAY_DEPENDENT_PRICE}.
		 *
		 * @since 2.1.20
		 *
		 * @return bool
		 */
		public function supports_gateway_dependent_price(): bool {
			return $this->supports( self::FEATURE_GATEWAY_DEPENDENT_PRICE );
		}

		/**
		 * Determines whether this method restricts its fee to chosen payment methods (#1144).
		 *
		 * Named predicate over {@see self::FEATURE_FEE_PAYMENTS}.
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		public function supports_fee_payments(): bool {
			return $this->supports( self::FEATURE_FEE_PAYMENTS );
		}

		/**
		 * The payment gateway ids the merchant limited the fee to; empty means «every payment method».
		 *
		 * @since 2.0.2
		 *
		 * @return string[]
		 */
		public function get_fee_payments(): array {
			return Fee_Payments::normalize( $this->get_option( Fee_Payments::OPTION_KEY, [] ) );
		}

		/**
		 * Whether the fee applies to `$package`, given the payment method the customer chose.
		 *
		 * The rule is the v1 CDEK plugin's (2.2.5.5, `class-wc-edostavka-shipping-method.php:883`):
		 *
		 * - a method that did not declare {@see self::FEATURE_FEE_PAYMENTS}, or an empty list → the fee
		 *   applies, always;
		 * - a list → the fee applies only when the chosen payment method is in it, so while NO method is
		 *   chosen yet (the cart page, a first visit to the order form before WooCommerce saved one) it
		 *   does not.
		 *
		 * The chosen method is read from the package, where {@see Fee_Payments} puts it, and from the
		 * session when the package carries none — the same two places, in the same order, that key the
		 * rate cache ({@see self::get_rate_cache_context()}), so a cached rate and the fee in it agree.
		 *
		 * @since 2.0.2
		 *
		 * @param array $package WooCommerce shipping package.
		 * @return bool
		 */
		public function fee_applies_for_package( array $package ): bool {

			if ( ! $this->supports_fee_payments() ) {
				return true;
			}

			$allowed = $this->get_fee_payments();

			if ( [] === $allowed ) {
				return true;
			}

			$chosen = $this->payment_method_for_package( $package );

			return '' !== $chosen && in_array( $chosen, $allowed, true );
		}

		/**
		 * {@see Shipping_Helper::apply_fee()} behind {@see self::fee_applies_for_package()}: the cost
		 * comes back untouched when the chosen payment method is outside the merchant's list.
		 *
		 * @since 2.0.2
		 *
		 * @param float  $cost             base shipping cost.
		 * @param string $fee              fee value (e.g. `250` or `5%`).
		 * @param float  $base_for_percent base amount for a percentage fee.
		 * @param array  $package          WooCommerce shipping package.
		 * @return float
		 */
		protected function apply_fee_for_package( float $cost, string $fee, float $base_for_percent, array $package ): float {
			return $this->fee_applies_for_package( $package ) ? Shipping_Helper::apply_fee( $cost, $fee, $base_for_percent ) : $cost;
		}

		/**
		 * Determines whether this method limits its calculated cost to a merchant-set range.
		 *
		 * Named predicate over {@see self::FEATURE_COST_LIMITS}.
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		public function supports_cost_limits(): bool {
			return $this->supports( self::FEATURE_COST_LIMITS );
		}

		/**
		 * Determines whether this method is kept away from orders below or above a merchant-set amount.
		 *
		 * Named predicate over {@see self::FEATURE_ORDER_AMOUNT_LIMITS}.
		 *
		 * @since 2.0.19
		 *
		 * @return bool
		 */
		public function supports_order_amount_limits(): bool {
			return $this->supports( self::FEATURE_ORDER_AMOUNT_LIMITS );
		}

		/**
		 * The order amount below which the method is not offered, or `0.0` for «no minimum» (also for a method that did
		 * not declare {@see self::FEATURE_ORDER_AMOUNT_LIMITS}).
		 *
		 * @since 2.0.19
		 *
		 * @return float
		 */
		public function get_min_order_amount(): float {
			return $this->get_order_amount_limit( static::OPTION_MIN_ORDER_AMOUNT );
		}

		/**
		 * The order amount above which the method is not offered, or `0.0` for «no maximum» (also for a method that did
		 * not declare {@see self::FEATURE_ORDER_AMOUNT_LIMITS}).
		 *
		 * @since 2.0.19
		 *
		 * @return float
		 */
		public function get_max_order_amount(): float {
			return $this->get_order_amount_limit( static::OPTION_MAX_ORDER_AMOUNT );
		}

		/**
		 * Reads one order-amount bound; empty, 0, negative and malformed values are «no bound».
		 *
		 * @since 2.0.19
		 *
		 * @param string $option the option key.
		 * @return float
		 */
		private function get_order_amount_limit( string $option ): float {

			if ( ! $this->supports_order_amount_limits() ) {
				return 0.0;
			}

			return Shipping_Helper::normalize_cost_limit( $this->get_option( $option, '' ) ) ?? 0.0;
		}

		/**
		 * The package with its amounts in the shop currency ({@see Shop_Currency}), for what is compared with the
		 * method's own settings and for a carrier that declared {@see self::FEATURE_SHOP_CURRENCY}.
		 *
		 * The admin order wizard's package is left alone: it is built from an order, not from a buyer's cart, so the
		 * currency active in the manager's request says nothing about its amounts.
		 *
		 * @param array $package WooCommerce shipping package.
		 * @return array
		 */
		private function package_in_shop_currency( array $package ): array {
			return $this->admin_rate_calculation ? $package : Shop_Currency::package( $package );
		}

		/**
		 * Whether the order amount of `$package` is inside the merchant's bounds; an amount equal to a bound is inside.
		 *
		 * The amount is {@see self::price_order_amount()}: the same one the markup and the free-shipping threshold use,
		 * after the coupon discounts.
		 *
		 * @since 2.0.19
		 * @since 2.1.9 After the coupon discounts (it was the subtotal before them).
		 *
		 * @param array $package WooCommerce shipping package.
		 * @return bool
		 */
		private function order_amount_within_limits( array $package ): bool {

			$amount = $this->price_order_amount( $this->package_in_shop_currency( $package ) );
			$min    = $this->get_min_order_amount();
			$max    = $this->get_max_order_amount();

			return ! ( ( $min > 0 && $amount < $min ) || ( $max > 0 && $amount > $max ) );
		}

		/**
		 * Determines whether this method can be limited to (or kept out of) cities.
		 *
		 * Named predicate over {@see self::FEATURE_CITY_LIMIT}.
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		public function supports_city_limit(): bool {
			return $this->supports( self::FEATURE_CITY_LIMIT );
		}

		/**
		 * Determines whether the carrier takes the package in the shop currency and quotes in it.
		 *
		 * Named predicate over {@see self::FEATURE_SHOP_CURRENCY}.
		 *
		 * @since 2.1.40
		 *
		 * @return bool
		 */
		public function supports_shop_currency(): bool {
			return $this->supports( self::FEATURE_SHOP_CURRENCY );
		}

		/**
		 * The lowest cost the customer may pay, or `null` for «no limit» (also for a method that did not
		 * declare {@see self::FEATURE_COST_LIMITS}).
		 *
		 * @since 2.0.2
		 *
		 * @return float|null
		 */
		public function get_min_cost(): ?float {
			return $this->supports_cost_limits() ? Shipping_Helper::normalize_cost_limit( $this->get_option( self::OPTION_MIN_COST, '' ) ) : null;
		}

		/**
		 * The highest cost the customer may pay, or `null` for «no limit» (also for a method that did not
		 * declare {@see self::FEATURE_COST_LIMITS}).
		 *
		 * @since 2.0.2
		 *
		 * @return float|null
		 */
		public function get_max_cost(): ?float {
			return $this->supports_cost_limits() ? Shipping_Helper::normalize_cost_limit( $this->get_option( self::OPTION_MAX_COST, '' ) ) : null;
		}

		/**
		 * Limits a calculated cost to the merchant's range.
		 *
		 * The framework already runs this over every rate of a method that declared
		 * {@see self::FEATURE_COST_LIMITS}, at the end of {@see self::calculate_rate()} (only the rounding to kopecks
		 * comes later) — after the
		 * carrier's `rate_package()` (so after its fee, {@see self::apply_fee_for_package()}, and after its
		 * free-shipping rule), after the declared price features ({@see self::apply_price_features()}) and
		 * after the box-packing cost. A carrier therefore calls this only if it
		 * needs the limited number earlier, for example to compare it with something; calling it twice is
		 * harmless, the result does not change.
		 *
		 * A cost of `0` or below is returned as is: a free rate stays free, the minimum does not make it paid.
		 *
		 * @since 2.0.2
		 *
		 * @param float $cost calculated cost.
		 * @return float
		 */
		public function apply_cost_limits( float $cost ): float {
			return Shipping_Helper::limit_cost( $cost, $this->get_min_cost(), $this->get_max_cost() );
		}

		/**
		 * The total cost of a rate, whatever shape its cost has (a number, or a per-item cost array).
		 *
		 * @since 2.0.2
		 *
		 * @param Shipping_Rate $rate rate.
		 * @return float `0.0` for a cost that is not numeric.
		 */
		private static function rate_cost_total( Shipping_Rate $rate ): float {

			$cost = $rate->get_cost();

			if ( is_array( $cost ) ) {
				return (float) array_sum( array_filter( $cost, 'is_numeric' ) );
			}

			return is_numeric( $cost ) ? (float) $cost : 0.0;
		}

		/**
		 * Applies the cost limits to a rate, whatever shape its cost has.
		 *
		 * **What is clamped.** The FINAL price: the carrier's price, its fee and the box-packing cost together
		 * (the number the customer sees), so «minimum = maximum» is exactly the price paid. **What «free» means.**
		 * Whether the rate is free is decided from the carrier's own price, BEFORE packaging is added: a carrier
		 * price of 0 (a «free from» threshold, a free-shipping coupon) is never raised to the minimum, even when a
		 * box cost makes the final price positive; the box cost stays as the only charge. The maximum still bounds
		 * a free rate's final price. A rate the carrier priced above 0 is held to both limits.
		 *
		 * A per-item cost array (WooCommerce taxes each entry by its own class) is scaled proportionally to
		 * the limited total, so the mix of the entries is kept. The limits are on the rate cost BEFORE tax; an
		 * explicit `taxes` array a carrier passed in the rate args is not recomputed.
		 *
		 * @since 2.0.2
		 *
		 * @param Shipping_Rate $rate         calculated rate (carrier price + fee + box cost).
		 * @param bool          $carrier_free whether the carrier priced the rate at 0 before packaging was added.
		 * @return Shipping_Rate
		 */
		private function limit_rate_cost( Shipping_Rate $rate, bool $carrier_free = false ): Shipping_Rate {

			$total   = self::rate_cost_total( $rate );
			$limited = Shipping_Helper::limit_cost( $total, $carrier_free ? null : $this->get_min_cost(), $this->get_max_cost() );

			return self::rate_with_total( $rate, $limited );
		}

		/**
		 * A rate whose total cost is `$total`, whatever shape its cost has.
		 *
		 * A number is replaced. A per-item cost array (WooCommerce taxes each entry by its own class) is scaled
		 * proportionally, so the mix of the entries is kept. An array that sums to 0 has nothing to scale: a `$total`
		 * of 0 zeroes it, and a positive `$total` (a markup on a free carrier price) is carried by one extra
		 * `woodev_surcharge` entry, the way the box cost rides in `woodev_packaging`. WooCommerce taxes that entry
		 * like any other cost key, so the markup is taxed as the shop's shipping tax settings say. A cost that is
		 * neither (a formula string) is left alone.
		 *
		 * @since 2.0.19
		 *
		 * @param Shipping_Rate $rate  rate.
		 * @param float         $total the total the rate should cost.
		 * @return Shipping_Rate the same rate when nothing changes.
		 */
		private static function rate_with_total( Shipping_Rate $rate, float $total ): Shipping_Rate {

			$cost    = $rate->get_cost();
			$current = self::rate_cost_total( $rate );

			if ( ( ! is_array( $cost ) && ! is_numeric( $cost ) ) || $total === $current ) {
				return $rate;
			}

			if ( ! is_array( $cost ) ) {
				return $rate->with_cost( $total );
			}

			if ( $current <= 0 && $total > 0 ) {
				$cost['woodev_surcharge'] = $total - $current;

				return $rate->with_cost( $cost );
			}

			$factor = $current > 0 ? $total / $current : 0.0;

			foreach ( $cost as $key => $part ) {
				if ( is_numeric( $part ) ) {
					$cost[ $key ] = (float) $part * $factor;
				}
			}

			return $rate->with_cost( $cost );
		}

		/**
		 * The rate with the customer's price in whole kopecks ({@see Shipping_Helper::round_half_up()}) — the last
		 * step of {@see self::calculate_rate()}, over every rate, whatever features the method declared.
		 *
		 * The carrier's own price ({@see Shipping_Rate::get_carrier_cost()}) stays as the carrier quoted it.
		 *
		 * @since 2.1.39
		 *
		 * @param Shipping_Rate $rate priced rate.
		 * @return Shipping_Rate the same rate when its cost is already in kopecks, or is not a number.
		 */
		private static function round_rate_to_kopecks( Shipping_Rate $rate ): Shipping_Rate {

			$cost = $rate->get_cost();

			if ( is_array( $cost ) ) {
				$rounded = Shipping_Helper::round_cost_parts( $cost );

				return $rounded == $cost ? $rate : $rate->with_cost( $rounded ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- `100` and `100.0` are the same price.
			}

			if ( ! is_numeric( $cost ) ) {
				return $rate;
			}

			$rounded = Shipping_Helper::round_half_up( (float) $cost );

			return (float) $cost === $rounded ? $rate : $rate->with_cost( $rounded );
		}

		/**
		 * Determines whether this method adds the merchant's markup to the carrier's price.
		 *
		 * Named predicate over {@see self::FEATURE_MARKUP}.
		 *
		 * @since 2.0.19
		 *
		 * @return bool
		 */
		public function supports_markup(): bool {
			return $this->supports( self::FEATURE_MARKUP );
		}

		/**
		 * Determines whether this method can become free from an order amount or by a coupon.
		 *
		 * Named predicate over {@see self::FEATURE_FREE_SHIPPING}.
		 *
		 * @since 2.0.19
		 *
		 * @return bool
		 */
		public function supports_free_shipping(): bool {
			return $this->supports( self::FEATURE_FREE_SHIPPING );
		}

		/**
		 * Determines whether this method rounds the price the customer sees.
		 *
		 * Named predicate over {@see self::FEATURE_ROUNDING}.
		 *
		 * @since 2.0.19
		 *
		 * @return bool
		 */
		public function supports_rounding(): bool {
			return $this->supports( self::FEATURE_ROUNDING );
		}

		/**
		 * Determines whether the merchant controls the delivery period shown to the customer.
		 *
		 * Named predicate over {@see self::FEATURE_DELIVERY_TIME}.
		 *
		 * @since 2.0.19
		 *
		 * @return bool
		 */
		public function supports_delivery_time(): bool {
			return $this->supports( self::FEATURE_DELIVERY_TIME );
		}

		/**
		 * Prices the carrier's rate with the declared price features, in their fixed order.
		 *
		 * The order is the one the Yandex and CDEK plugins used before these features existed, so a plugin that moves
		 * to them quotes the same price:
		 *
		 * 1. the markup ({@see self::FEATURE_MARKUP}) — a fixed amount, or a percentage of the order amount or of
		 *    the carrier's price; restricted to the chosen payment methods when {@see self::FEATURE_FEE_PAYMENTS}
		 *    is declared too ({@see self::apply_fee_for_package()});
		 * 2. free shipping ({@see self::FEATURE_FREE_SHIPPING}) — an order amount ABOVE the threshold, or an applied
		 *    coupon that grants free shipping, makes the price 0. Exactly AT the threshold the carrier's price is
		 *    quoted without the markup: the order is not free yet, and both plugins kept that on purpose;
		 * 3. the rounding ({@see self::FEATURE_ROUNDING}) — a price of 0 stays 0.
		 *
		 * The order amount is the cart subtotal after the coupon discounts ({@see self::price_order_amount()}); the
		 * threshold can be measured before them ({@see self::OPTION_FREE_SHIPPING_BEFORE_DISCOUNT}). The box cost and the cost limits ({@see self::FEATURE_COST_LIMITS}) come after this, in
		 * {@see self::calculate_rate()}.
		 *
		 * @since 2.0.19
		 * @since 2.1.40 The free-shipping threshold is measured in the shop currency; a percentage markup stays on the
		 *              package the carrier priced.
		 *
		 * @param Shipping_Rate $rate         the carrier's rate.
		 * @param array         $package      the package `rate_package()` received.
		 * @param array         $shop_package the same package in the shop currency, for the free-shipping threshold.
		 * @return Shipping_Rate the same rate when the method declared none of the three features.
		 */
		private function apply_price_features( Shipping_Rate $rate, array $package, array $shop_package ): Shipping_Rate {

			if ( ! $this->supports_markup() && ! $this->supports_free_shipping() && ! $this->supports_rounding() ) {
				return $rate;
			}

			$order_amount    = $this->price_order_amount( $package );
			$threshold       = $this->get_free_shipping_threshold();
			$checked_amount  = $this->threshold_order_amount( $shop_package );
			$above_threshold = $threshold > 0 && $checked_amount > $threshold;
			$at_threshold    = $threshold > 0 && $checked_amount === $threshold;
			$price           = self::rate_cost_total( $rate );

			// exactly at the threshold the order is not free yet and carries no markup either (the Yandex/CDEK v1 behaviour)
			if ( $this->supports_markup() && ! $at_threshold ) {
				$price = $this->apply_markup( $price, $order_amount, $package );
			}

			if ( $above_threshold || $this->free_shipping_coupon_applies( $package ) ) {
				$price = 0.0;
			}

			if ( $this->supports_rounding() ) {
				$price = Shipping_Helper::round_cost_to_step(
					$price,
					(string) $this->get_option( static::OPTION_ROUNDING, 'none' ),
					(string) $this->get_option( static::OPTION_ROUNDING_STEP, '10' )
				);
			}

			return self::rate_with_total( $rate, $price );
		}

		/**
		 * Adds the merchant's markup to a price.
		 *
		 * @since 2.0.19
		 *
		 * @param float $price        the carrier's price.
		 * @param float $order_amount see {@see self::price_order_amount()}.
		 * @param array $package      WooCommerce shipping package.
		 * @return float
		 */
		private function apply_markup( float $price, float $order_amount, array $package ): float {

			$markup = $this->get_option( static::OPTION_MARKUP, '' );
			$markup = is_scalar( $markup ) ? str_replace( ',', '.', trim( (string) $markup ) ) : '';
			$base   = 'shipping' === $this->get_option( static::OPTION_MARKUP_BASE, 'order' ) ? $price : $order_amount;

			return $this->apply_fee_for_package( $price, $markup, $base, $package );
		}

		/**
		 * The order amount above which delivery is free, or `0.0` for «no threshold» (also for a method that did not
		 * declare {@see self::FEATURE_FREE_SHIPPING}).
		 *
		 * @since 2.0.19
		 *
		 * @return float
		 */
		public function get_free_shipping_threshold(): float {

			if ( ! $this->supports_free_shipping() ) {
				return 0.0;
			}

			return Shipping_Helper::normalize_cost_limit( $this->get_option( static::OPTION_FREE_SHIPPING_FROM, '' ) ) ?? 0.0;
		}

		/**
		 * Whether an applied coupon makes `$package` ship free: the method declared {@see self::FEATURE_FREE_SHIPPING},
		 * the merchant switched the coupon option on, the shop uses coupons, and one of the coupons grants free shipping.
		 *
		 * @since 2.0.19
		 *
		 * @param array $package WooCommerce shipping package.
		 * @return bool
		 */
		private function free_shipping_coupon_applies( array $package ): bool {

			if ( ! $this->supports_free_shipping() || 'yes' !== $this->get_option( static::OPTION_FREE_SHIPPING_COUPON, 'no' ) ) {
				return false;
			}

			if ( ! self::coupons_enabled() ) {
				return false;
			}

			foreach ( (array) ( $package['applied_coupons'] ?? [] ) as $code ) {
				if ( $this->coupon_grants_free_shipping( (string) $code ) ) {
					return true;
				}
			}

			return false;
		}

		/**
		 * Whether one coupon grants free shipping.
		 *
		 * `protected` as a test seam: a probe overrides this one line rather than `WC_Coupon` having to exist in the
		 * unit-test process.
		 *
		 * @since 2.0.19
		 *
		 * @param string $code coupon code.
		 * @return bool
		 */
		protected function coupon_grants_free_shipping( string $code ): bool {

			if ( ! class_exists( '\WC_Coupon' ) ) {
				return false;
			}

			$coupon = new \WC_Coupon( $code );

			return (bool) $coupon->get_free_shipping();
		}

		/**
		 * Whether the shop uses coupons at all; the coupon switch is shown and honoured only then.
		 *
		 * @since 2.0.19
		 *
		 * @return bool
		 */
		private static function coupons_enabled(): bool {
			return function_exists( 'wc_coupons_enabled' ) && wc_coupons_enabled();
		}

		/**
		 * The order amount a percentage markup and the minimum/maximum order amount are measured on, and the
		 * free-shipping threshold by default: the cart subtotal less the coupon discounts, the way WooCommerce's
		 * Free shipping measures it (the discount tax is taken off too while prices are shown with tax). The same
		 * amount with and without a coupon.
		 *
		 * With a coupon applied the amount comes from the package itself ({@see Order_Amount::PACKAGE_KEY}): the
		 * cart puts it there before WooCommerce hashes the package, so a change of the discount is a new package and a
		 * recalculation, not a rate served from the session. A package without it (built outside the cart, such as the
		 * admin order wizard's) is measured on its subtotal, or on its contents cost while it carries a coupon — that
		 * one is already after the discounts.
		 *
		 * @since 2.0.19
		 * @since 2.1.9 After the coupon discounts, with and without a coupon (it was the subtotal before them while
		 *              a coupon was applied).
		 *
		 * @param array $package WooCommerce shipping package.
		 * @return float
		 */
		private function price_order_amount( array $package ): float {

			$prepared = self::numeric_amount( $package[ Order_Amount::PACKAGE_KEY ] ?? null );
			$subtotal = self::numeric_amount( $package['cart_subtotal'] ?? null );
			$contents = self::numeric_amount( $package['contents_cost'] ?? null );

			if ( null !== $prepared ) {
				$amount = $prepared;
			} elseif ( null === $subtotal ) {
				$amount = $contents ?? 0.0;
			} else {
				$amount = ! empty( $package['applied_coupons'] ) ? ( $contents ?? $subtotal ) : $subtotal;
			}

			return Order_Amount::normalize( $amount );
		}

		/**
		 * The order amount the free-shipping threshold is measured on: {@see self::price_order_amount()} (after the
		 * coupon discounts), or the cart subtotal before them when the merchant chose so
		 * ({@see self::OPTION_FREE_SHIPPING_BEFORE_DISCOUNT}).
		 *
		 * @since 2.1.9
		 *
		 * @param array $package WooCommerce shipping package.
		 * @return float
		 */
		private function threshold_order_amount( array $package ): float {

			if ( 'yes' !== $this->get_option( static::OPTION_FREE_SHIPPING_BEFORE_DISCOUNT, 'no' ) ) {
				return $this->price_order_amount( $package );
			}

			return Order_Amount::normalize( self::numeric_amount( $package['cart_subtotal'] ?? null ) ?? self::numeric_amount( $package['contents_cost'] ?? null ) ?? 0.0 );
		}

		/**
		 * A package amount as a number, `null` when it is missing or not numeric.
		 *
		 * @since 2.1.9
		 *
		 * @param mixed $value raw package value.
		 * @return float|null
		 */
		private static function numeric_amount( $value ): ?float {
			return is_numeric( $value ) ? (float) $value : null;
		}

		/**
		 * Turns the delivery days a carrier reported ({@see Shipping_Rate::with_delivery_days()}) into the rate's
		 * `delivery_time`.
		 *
		 * With {@see self::FEATURE_DELIVERY_TIME} declared, the merchant's extra days are added to both ends, and a
		 * merchant who switched the period off gets none — not even one the carrier wrote as text. A method that did not
		 * declare it still gets the reported days formatted, without extra days. A period that is 0 at both ends is not
		 * shown.
		 *
		 * @since 2.0.19
		 *
		 * @param Shipping_Rate $rate the carrier's rate.
		 * @return Shipping_Rate
		 */
		private function apply_delivery_days( Shipping_Rate $rate ): Shipping_Rate {

			if ( $this->supports_delivery_time() && 'yes' !== $this->get_option( static::OPTION_SHOW_DELIVERY_TIME, 'yes' ) ) {
				return '' === (string) $rate->get_arg( 'delivery_time', '' ) ? $rate : $rate->with_args( [ 'delivery_time' => '' ] );
			}

			$days = $rate->get_delivery_days();

			if ( null === $days ) {
				return $rate;
			}

			$extra = $this->get_extra_delivery_days();
			$min   = $days['min'] + $extra;
			$max   = max( $days['min'], $days['max'] ) + $extra;

			if ( $min <= 0 && $max <= 0 ) {
				return $rate;
			}

			return $rate->with_args( [ 'delivery_time' => Shipping_Helper::format_delivery_time( $min, $max ) ] );
		}

		/**
		 * The whole days the merchant adds to the delivery period; `0` when none, malformed, negative, or the method
		 * did not declare {@see self::FEATURE_DELIVERY_TIME}.
		 *
		 * @since 2.0.19
		 *
		 * @return int
		 */
		public function get_extra_delivery_days(): int {

			if ( ! $this->supports_delivery_time() ) {
				return 0;
			}

			$days = $this->get_option( static::OPTION_EXTRA_DELIVERY_DAYS, '' );

			return is_numeric( $days ) ? max( 0, (int) $days ) : 0;
		}

		/**
		 * Validates the `min_cost` field: empty, a number not below zero, and not above the maximum.
		 *
		 * **The pair is validated together.** WooCommerce saves the fields one by one and keeps the earlier
		 * ones when a later one throws, so refusing only the maximum would still store the new minimum and
		 * leave a pair the merchant was told is forbidden. A contradicting pair is therefore refused HERE, the
		 * first field of the pair (one clear error), and {@see self::validate_max_cost_field()} then keeps the
		 * saved maximum too: neither is changed. The maximum compared against is the one that will be stored
		 * (the posted one, or the saved one when the posted one is itself invalid).
		 *
		 * @since 2.0.2
		 *
		 * @param string $key   field key.
		 * @param mixed  $value posted value.
		 * @return string
		 * @throws \Exception When the value is not a non-negative number, or is above the maximum.
		 */
		public function validate_min_cost_field( $key, $value ) {

			$min = $this->validate_cost_limit_value( $value, __( 'Минимальная стоимость доставки должна быть числом не меньше нуля.', 'woodev-plugin-framework' ) );
			$max = $this->get_effective_cost_limit( self::OPTION_MAX_COST );

			if ( '' !== $min && null !== $max && (float) $min > $max ) {
				throw new \Exception( __( 'Минимальная стоимость доставки не может быть больше максимальной. Значения не сохранены.', 'woodev-plugin-framework' ) );
			}

			return $min;
		}

		/**
		 * Validates the `max_cost` field: empty, a number not below zero, and not below the minimum.
		 *
		 * See {@see self::validate_min_cost_field()}: a contradicting pair is reported once, by the minimum, and
		 * here the SAVED maximum is kept without a second error, so neither of the two changes. When the
		 * posted minimum is itself invalid (and so is not stored), the maximum is compared with the saved
		 * minimum and refused here with its own error.
		 *
		 * @since 2.0.2
		 *
		 * @param string $key   field key.
		 * @param mixed  $value posted value.
		 * @return string
		 * @throws \Exception When the value is not a non-negative number, or is below the minimum that stays in force.
		 */
		public function validate_max_cost_field( $key, $value ) {

			$max = $this->validate_cost_limit_value( $value, __( 'Максимальная стоимость доставки должна быть числом не меньше нуля.', 'woodev-plugin-framework' ) );
			$min = $this->get_effective_cost_limit( self::OPTION_MIN_COST );

			if ( '' === $max || null === $min || (float) $max >= $min ) {
				return $max;
			}

			if ( null !== $this->get_posted_cost_limit( self::OPTION_MIN_COST ) ) {
				// the minimum validator already refused the pair with its error; keep the saved maximum
				return $this->normalize_saved_cost_limit( self::OPTION_MAX_COST );
			}

			throw new \Exception( __( 'Максимальная стоимость доставки не может быть меньше минимальной.', 'woodev-plugin-framework' ) );
		}

		/**
		 * The valid value a limit field was posted with, or `null` when it was left empty or is invalid.
		 *
		 * @since 2.0.2
		 *
		 * @param string $option `min_cost` or `max_cost`.
		 * @return float|null
		 */
		private function get_posted_cost_limit( string $option ): ?float {

			$post_data = (array) $this->get_post_data();
			$posted    = $post_data[ $this->get_field_key( $option ) ] ?? '';

			if ( ! is_scalar( $posted ) ) {
				return null;
			}

			return Shipping_Helper::normalize_cost_limit( wc_format_decimal( trim( stripslashes( (string) $posted ) ) ) );
		}

		/**
		 * The limit that will be in force after the form is saved: the posted one when it is valid, an empty
		 * posted one meaning «no limit», and the saved one when the posted one is invalid (then it is refused
		 * and the saved value stays).
		 *
		 * @since 2.0.2
		 *
		 * @param string $option `min_cost` or `max_cost`.
		 * @return float|null `null` for «no limit».
		 */
		private function get_effective_cost_limit( string $option ): ?float {

			$post_data = (array) $this->get_post_data();
			$posted    = $post_data[ $this->get_field_key( $option ) ] ?? '';

			if ( null === $posted || ( is_scalar( $posted ) && '' === trim( (string) $posted ) ) ) {
				return null;
			}

			$limit = $this->get_posted_cost_limit( $option );

			return null !== $limit ? $limit : Shipping_Helper::normalize_cost_limit( $this->get_option( $option, '' ) );
		}

		/**
		 * The saved value of a limit as a decimal string, `''` when none or unusable.
		 *
		 * @since 2.0.2
		 *
		 * @param string $option `min_cost` or `max_cost`.
		 * @return string
		 */
		private function normalize_saved_cost_limit( string $option ): string {

			$limit = Shipping_Helper::normalize_cost_limit( $this->get_option( $option, '' ) );

			return null === $limit ? '' : wc_format_decimal( (string) $limit );
		}

		/**
		 * Normalises one posted cost limit to a stored decimal string, or refuses it.
		 *
		 * @since 2.0.2
		 *
		 * @param mixed  $value   posted value.
		 * @param string $message error text for an invalid value.
		 * @return string `''` for no limit, otherwise the decimal.
		 * @throws \Exception When the value is not a non-negative number.
		 */
		private function validate_cost_limit_value( $value, string $message ): string {

			if ( null === $value || ! is_scalar( $value ) ) {
				return '';
			}

			$value = trim( stripslashes( (string) $value ) );

			if ( '' === $value ) {
				return '';
			}

			$limit = Shipping_Helper::normalize_cost_limit( wc_format_decimal( $value ) );

			if ( null === $limit ) {
				throw new \Exception( $message );
			}

			return wc_format_decimal( $value );
		}

		/**
		 * Everything the rate of this method depends on, as plain data — the identity of a cached rate.
		 *
		 * Two calculations with an equal context MUST produce the same rate; the rate cache serves
		 * the first one's answer for the second. **Opting in to {@see self::FEATURE_RATE_CACHE} is
		 * declaring that this array is complete** for the carrier.
		 *
		 * The default is what the framework itself can see: the method and instance, the saved instance
		 * settings, the effective packing mode, the package lines (product, variation, quantity,
		 * dimensions, weight, shipping class, virtual flag) with the store's dimension/weight units
		 * and currency, the contents cost, the destination, the payment and — for a method with a
		 * pickup type — the point selected for THIS method, with the locality it was selected in.
		 *
		 * THE DESTINATION goes down to the street, except for a pickup method
		 * ({@see self::is_pickup_shipping()}): its price follows the settlement and the point, so only
		 * country, state and city are keyed — a postcode or a flat number being typed is not a new quote.
		 * While the pickup part names no settlement locality, `destination` also holds the location
		 * `record`'s key, or the postcode when no record names the settlement: two same-named
		 * settlements of a region must not share a rate.
		 *
		 * THE PAYMENT is `cod`: whether the chosen method is payment on receipt (the gateways of the
		 * `woodev_shipping_insurance_cod_gateways` filter). A method that declared
		 * {@see self::FEATURE_GATEWAY_DEPENDENT_PRICE} gets `payment`, the gateway id, instead; one that
		 * declared {@see self::FEATURE_FEE_PAYMENTS} also gets `fee_applies`.
		 *
		 * A carrier whose price reads what the default leaves out — a pickup quote that sends the
		 * postcode, say — adds it in its own override.
		 *
		 * A carrier overrides it, calls the parent and adds what only it knows: credentials, the
		 * account or origin read from global plugin settings (those are NOT instance settings, so a
		 * change to them would otherwise keep serving the old tariff), and any request parameter
		 * its `rate_package()` reads that is not on the list above. Values must be scalars, `null` or
		 * arrays of them, and finite: anything else disables caching for that call.
		 *
		 * Public, not protected, because {@see Shipping_Rate_Cache} reads it from outside the class.
		 *
		 * @since 2.0.2
		 * @since 2.0.19 A method that declared {@see self::FEATURE_MARKUP} or {@see self::FEATURE_FREE_SHIPPING}
		 *               adds the applied coupons and the order amount those features measure.
		 * @since 2.1.20 A pickup method is no longer keyed by postcode and street, and the gateway id is replaced
		 *               by the `cod` flag unless the method declared {@see self::FEATURE_GATEWAY_DEPENDENT_PRICE}.
		 *               The instance settings are the saved row, not the array WooCommerce writes into on read.
		 * @since 2.1.39 With `woocommerce_shipping_{id}_instance_option` hooked, the filtered settings are keyed too.
		 * @since 2.1.40 While the buyer pays in another currency, the converted shop-currency amounts are keyed too, and
		 *              whether the carrier declared {@see self::FEATURE_SHOP_CURRENCY}.
		 * @since 2.1.54 A method whose class declares {@see self::declares_delivery_on_receipt()} adds
		 *              `delivery_on_receipt`: whether the delivery price is collected on receipt for this package.
		 *
		 * @param array $package WooCommerce shipping package.
		 *
		 * @return array<string, mixed>
		 */
		public function get_rate_cache_context( array $package ): array {

			$context = Shipping_Rate_Cache::package_context( $package );

			$context['method']   = (string) $this->get_id();
			$context['instance'] = property_exists( $this, 'instance_id' ) ? (int) $this->instance_id : 0;
			$context['settings'] = $this->saved_instance_settings();

			// the same buyer-currency amounts convert differently once the exchange rate moves, so the converted amounts
			// (the threshold's, and the carrier's if it takes them) are keyed too; without a conversion the key stays as it was
			$calculated = $this->package_in_shop_currency( $package );

			if ( $calculated !== $package ) {
				$context['shop_amounts'] = Shop_Currency::money_values( $calculated );
				// which of the two packages the carrier prices: a method that has just switched must not reuse the old quote
				$context['shop_currency_carrier'] = $this->supports_shop_currency();
			}

			// a shop filter may answer a setting differently per buyer; without one the key stays what it was
			$filtered = $this->filtered_instance_settings( $context['settings'] );

			if ( [] !== $filtered ) {
				$context['filtered_settings'] = $filtered;
			}

			$context['packing']  = [
				'enabled'   => $this->supports_box_packing(),
				'algorithm' => $this->supports_box_packing() ? $this->get_packing_algorithm() : '',
			];

			// the boxes are what the `boxes` algorithm packs into: a changed list is a different parcel, so a different quote (#1138)
			if ( \Woodev_Packer_Dispatcher::ALGORITHM_BOXES === $context['packing']['algorithm'] ) {
				$context['packing']['boxes'] = Shipping_Rate_Cache::boxes_context();
				$context['packing']['carrier_boxes'] = $this->get_plugin()->get_packaging_settings()->get_boxes();
				$context['packing']['leftovers'] = $this->get_unpacked_algorithm();
				$context['packing']['values'] = Packaging::get_value_context( (array) ( $package['contents'] ?? [] ) );
			}

			if ( $this->supports_gateway_dependent_price() ) {
				$context['payment'] = $this->payment_method_for_package( $package );
			} else {
				$context['cod'] = $this->is_cod_gateway( $this->payment_method_for_package( $package ) );
			}

			// the merchant's «only these payment methods» list tells prepaid gateways apart: its answer prices the rate
			if ( $this->supports_fee_payments() ) {
				$context['fee_applies'] = $this->fee_applies_for_package( $package );
			}

			// a carrier may quote differently when it collects the delivery price on receipt (#1475); a method whose
			// class did not declare the capability adds nothing, so its cache identity stays what it was
			if ( static::declares_delivery_on_receipt() ) {
				$context['delivery_on_receipt'] = Delivery_On_Receipt::applies( $this, $package );
			}

			// the free-shipping coupon and the order amount the threshold and a percentage markup are measured on
			// (after the coupon discounts) price the rate too; a method that declared neither feature adds
			// nothing, so its cache identity stays what it was
			if ( $this->supports_markup() || $this->supports_free_shipping() ) {

				$coupons = array_map( 'strval', (array) ( $package['applied_coupons'] ?? [] ) );

				sort( $coupons );

				$context['price'] = [
					'coupons' => $coupons,
					'amount'  => $this->price_order_amount( $package ),
				];

				// the threshold measured before the discounts is a second amount; off, the key stays what it was
				if ( $this->supports_free_shipping() && 'yes' === $this->get_option( static::OPTION_FREE_SHIPPING_BEFORE_DISCOUNT, 'no' ) ) {
					$context['price']['threshold_amount'] = $this->threshold_order_amount( $package );
				}

				// the effective answer, not the inputs: a coupon's free-shipping flag edited behind an unchanged code,
				// and the shop-wide coupon switch, both change the price without changing the codes above
				if ( $this->supports_free_shipping() ) {
					$context['price']['coupon_free'] = $this->free_shipping_coupon_applies( $package );
				}
			}

			if ( $this->supports_insurance() ) {
				$context['insurance'] = $this->resolve_insurance_for_package( $package );
			}

			// the chosen services AND their computed parameters (a declared value moves with the cart; the
			// instance settings above only hold the codes) — a method that declared none adds nothing, so
			// its cache identity is exactly what it was before services existed (#1145)
			if ( $this->supports_services() ) {
				$context['services'] = $this->resolve_services_for_package( $package );
			}

			$handler = $this->get_plugin()->get_pickup_handler();

			// `null` for a method that carries no pickup type; `point_id` is '' while nothing is chosen.
			$context['pickup'] = null === $handler ? null : $handler->get_selected_point_for_method( (string) $this->get_id() );

			// The classic checkout re-quotes after every typing pause: keyed by these, each digit is a new carrier request (#1974).
			if ( $this->is_pickup_shipping() ) {
				$context['destination'] = $this->pickup_destination( $context['destination'], (string) ( $context['pickup']['locality'] ?? '' ) );
			}

			return $context;
		}

		/**
		 * The destination of a pickup method's rate-cache key: country, state and city, without the street.
		 *
		 * While no settlement locality names the place, those three do not tell two same-named settlements of
		 * one region apart, so the key also holds `record` (the customer's location record) or, when there is
		 * no record of a settlement or deeper, the `postcode`.
		 *
		 * @since 2.1.20
		 *
		 * @param array<string, string> $destination The destination of {@see Shipping_Rate_Cache::package_context()}.
		 * @param string                $locality    The settlement locality of the pickup part, `''` when none.
		 * @return array<string, string>
		 */
		private function pickup_destination( array $destination, string $locality ): array {

			$narrowed = array_diff_key( $destination, array_flip( [ 'postcode', 'address', 'address_1', 'address_2' ] ) );

			if ( '' !== $locality ) {
				return $narrowed;
			}

			$record = $this->destination_record_key( strtoupper( $destination['country'] ) );

			if ( '' === $record ) {
				$narrowed['postcode'] = $destination['postcode'];
			} else {
				$narrowed['record'] = $record;
			}

			return $narrowed;
		}

		/**
		 * The key of the location record a carrier prices this customer by — the settlement-level one, else the
		 * current one — or `''` when it names no single place.
		 *
		 * @since 2.1.20
		 *
		 * @param string $country ISO country code of the destination, `''` when the package has none.
		 * @return string
		 */
		private function destination_record_key( string $country ): string {

			$country = '' === $country ? null : $country;

			try {
				$service = $this->get_plugin()->get_location_service();
				$record  = $service->get_customer_record_at( Location_Record::LEVEL_SETTLEMENT, $country );

				if ( null === $record ) {
					$current = $service->get_customer_record( $country );
					$record  = null === $current ? null : $current['record'];
				}
			} catch ( \Throwable $exception ) {
				// an unreadable record is no identity: the postcode stands in for it
				return '';
			}

			// a region holds many settlements, so its key tells none of them apart
			return null === $record || Location_Record::LEVEL_REGION === $record->level() ? '' : $record->key();
		}

		/**
		 * This instance's settings as SAVED in the database, for the rate-cache key.
		 *
		 * Never `$this->instance_settings`: `WC_Shipping_Method::get_instance_option()` writes into that array
		 * on first read (the default of a never-saved field, the fallback in place of a stored `''`), so the
		 * key built before a calculation differed from the one built after it and the cache never hit (#1974).
		 *
		 * @since 2.1.20
		 *
		 * @return array<string, mixed> Empty with no instance, or one never saved.
		 */
		private function saved_instance_settings(): array {

			$option = (string) $this->get_instance_option_key();
			$saved  = '' === $option ? [] : get_option( $option, [] );

			return is_array( $saved ) ? $saved : [];
		}

		/**
		 * This instance's settings as the `woocommerce_shipping_{id}_instance_option` filter answers them now, for
		 * the rate-cache key: a shop that changes a markup by customer group must not serve one buyer's price to
		 * another.
		 *
		 * Not read through `get_instance_option()`, for the reason given in {@see self::saved_instance_settings()}:
		 * the filter is applied here to the saved value, or to the field's default, as WooCommerce would.
		 *
		 * @since 2.1.39
		 *
		 * @param array<string, mixed> $saved the saved instance settings.
		 * @return array<string, mixed> Empty when nothing is hooked on the filter.
		 */
		private function filtered_instance_settings( array $saved ): array {

			$hook = 'woocommerce_shipping_' . $this->get_id() . '_instance_option';

			if ( ! has_filter( $hook ) ) {
				return [];
			}

			$fields   = (array) $this->get_instance_form_fields();
			$filtered = [];

			foreach ( array_keys( $saved + $fields ) as $key ) {
				$value = $saved[ $key ] ?? ( $fields[ $key ]['default'] ?? '' );

				$filtered[ $key ] = apply_filters( $hook, $value, $key, $this ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- WooCommerce's own hook.
			}

			return $filtered;
		}

		/**
		 * The payment method chosen at checkout, or `''` with no WooCommerce session (admin, REST).
		 *
		 * `protected` as a test seam, like the pickup handler's session readers: a probe overrides this
		 * one line rather than `WC()` having to exist in the unit-test process.
		 *
		 * @since 2.0.2
		 *
		 * @return string
		 */
		protected function chosen_payment_method(): string {

			if ( ! function_exists( 'WC' ) ) {
				return '';
			}

			$wc      = WC();
			$session = is_object( $wc ) && isset( $wc->session ) ? $wc->session : null;

			if ( ! is_object( $session ) ) {
				return '';
			}

			$chosen = $session->get( 'chosen_payment_method' );

			return is_scalar( $chosen ) ? (string) $chosen : '';
		}

		/**
		 * The payment method this rate is calculated for: the one on the package
		 * ({@see Fee_Payments::add_chosen_payment_to_packages()}), else the session's.
		 *
		 * @since 2.0.2
		 *
		 * @param array $package WooCommerce shipping package.
		 * @return string `''` when none is chosen yet.
		 */
		private function payment_method_for_package( array $package ): string {

			$on_package = $package[ Fee_Payments::PACKAGE_KEY ] ?? '';

			return is_string( $on_package ) && '' !== $on_package ? $on_package : $this->chosen_payment_method();
		}

		/**
		 * Determines whether this method has declared support for cash-on-delivery (COD) payment.
		 *
		 * Named predicate over {@see self::FEATURE_COD}: one point of change and a
		 * self-documenting capability surface (the convention from Woodev_Payment_Gateway's
		 * supports_*() wrappers).
		 *
		 * BACKWARD SAFETY (issue #713): this answers "did this method DECLARE COD support",
		 * never "is COD actually possible right now" — that second question is domain logic
		 * (e.g. whether the chosen pickup point itself accepts cash) and belongs to the host
		 * plugin, not to this predicate. A method that never calls {@see self::add_support()}
		 * with `self::FEATURE_COD` simply returns `false` here and is otherwise completely
		 * unaffected: nothing in the framework starts refusing or removing a gateway, a rate,
		 * or anything else on the strength of this flag being absent.
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		public function supports_cod(): bool {
			return $this->supports( self::FEATURE_COD );
		}

		/**
		 * Determines whether this method has declared support for shipment insurance.
		 *
		 * Named predicate over {@see self::FEATURE_INSURANCE}. An opted-in method gets the
		 * insurance mode control; an undeclared method's resolver always disables insurance.
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		public function supports_insurance(): bool {
			return $this->supports( self::FEATURE_INSURANCE );
		}

		/**
		 * Carrier-defined default for an unsaved instance; override with INSURANCE_ALWAYS for CDEK.
		 *
		 * @since 2.0.2
		 *
		 * @return string One of the INSURANCE_* mode constants.
		 */
		protected function get_default_insurance_mode(): string {
			return self::INSURANCE_NONE;
		}

		/**
		 * Saved insurance mode, or the carrier's default before the first save.
		 *
		 * An invalid saved value disables insurance rather than accidentally adding a charge.
		 *
		 * @since 2.0.2
		 *
		 * @return string One of the INSURANCE_* mode constants.
		 */
		public function get_insurance_mode(): string {
			$mode = $this->get_option( self::OPTION_INSURANCE, $this->get_default_insurance_mode() );

			return in_array( $mode, [ self::INSURANCE_NONE, self::INSURANCE_ALWAYS, self::INSURANCE_DELIVERY_PAYMENT ], true ) ? $mode : self::INSURANCE_NONE;
		}

		/**
		 * Resolves insurance for a quote, using the same payment source as fee restrictions.
		 *
		 * No payment chosen yet disables the conditional mode, just like a restricted fee (#1144).
		 * Goods are valued after discounts and excluding tax, shipping and fees: the package's
		 * line_total values (already quantity-inclusive), or contents_cost for an aggregate package.
		 * The amount is in the store currency; the carrier owns any API currency conversion.
		 *
		 * @since 2.0.2
		 *
		 * @param array $package WooCommerce shipping package.
		 * @return array{enabled: bool, declared_value: float} Zero declared value when disabled.
		 */
		public function resolve_insurance_for_package( array $package ): array {
			if ( ! $this->supports_insurance() ) {
				return $this->resolve_insurance( '', 0.0 );
			}

			return $this->resolve_insurance( $this->payment_method_for_package( $package ), Shipping_Helper::get_package_declared_value( $package ) );
		}

		/**
		 * Resolves insurance for order creation through the same rule as the quote.
		 *
		 * Pass only this shipment's product lines for a split order; null means all shippable lines.
		 * Reads the order's payment method directly, never the current shopper's session. Line totals
		 * exclude tax and include discounts, matching the cart's line_total and CDEK's item cost.
		 *
		 * @since 2.0.2
		 * @since 2.1.42 For a method that declared {@see self::FEATURE_SHOP_CURRENCY}, an order placed in another
		 *              currency is valued in the shop currency ({@see Order\Order_Currency}).
		 *
		 * @param \WC_Order                     $order Order being shipped.
		 * @param \WC_Order_Item_Product[]|null $items Shipment lines, or null for all shippable lines.
		 * @return array{enabled: bool, declared_value: float} Zero declared value when disabled.
		 * @throws \UnexpectedValueException When such an order keeps no exchange rate.
		 */
		public function resolve_insurance_for_order( \WC_Order $order, ?array $items = null ): array {
			if ( ! $this->supports_insurance() ) {
				return $this->resolve_insurance( '', 0.0 );
			}

			return $this->resolve_insurance( (string) $order->get_payment_method(), Shipping_Helper::get_package_declared_value( [ 'contents' => $this->exported_contents( $order, $items ) ] ) );
		}

		/**
		 * The order's lines in the currency this method's export is made in.
		 *
		 * Converted lines are rounded on the running total, so together they are the converted whole — the same total
		 * {@see Order\Carrier_Order_Lines::from_order_in_shop_currency()} reconciles to.
		 *
		 * @param \WC_Order                     $order Order being shipped.
		 * @param \WC_Order_Item_Product[]|null $items Shipment lines, or null for all shippable lines.
		 * @return array<int, array{line_total: mixed}>
		 * @throws \UnexpectedValueException When the amounts must be converted and the order keeps no rate.
		 */
		private function exported_contents( \WC_Order $order, ?array $items ): array {
			$contents = self::order_contents( $order, $items );

			if ( ! $this->exports_converted_amounts( $order ) ) {
				return $contents;
			}

			$decimals  = wc_get_price_decimals();
			$total     = 0.0;
			$converted = 0.0;

			foreach ( $contents as $index => $line ) {
				$total                           += (float) $line['line_total'];
				$upto                             = round( Order\Order_Currency::to_shop( $order, $total ), $decimals );
				$contents[ $index ]['line_total'] = round( $upto - $converted, $decimals );
				$converted                        = $upto;
			}

			return $contents;
		}

		/**
		 * Whether the export of this order gives the carrier other numbers than the order stores.
		 *
		 * @param \WC_Order $order Order being shipped.
		 * @return bool
		 */
		private function exports_converted_amounts( \WC_Order $order ): bool {
			return $this->supports_shop_currency() && Order\Order_Currency::is_foreign( $order );
		}

		/**
		 * The order's lines as the `contents` of a package, for the value rules that read a package.
		 *
		 * @param \WC_Order                     $order Order being shipped.
		 * @param \WC_Order_Item_Product[]|null $items Shipment lines, or null for all shippable lines.
		 * @return array<int, array{line_total: mixed}>
		 */
		private static function order_contents( \WC_Order $order, ?array $items ): array {
			$contents = [];

			foreach ( null === $items ? $order->get_items( 'line_item' ) : $items as $item ) {
				if ( ! $item instanceof \WC_Order_Item_Product ) {
					continue;
				}

				$product = $item->get_product();

				if ( null === $items && ( ! $product || ! $product->needs_shipping() ) ) {
					continue;
				}

				$contents[] = [ 'line_total' => $item->get_total() ];
			}

			return $contents;
		}

		/**
		 * Shared quote/order decision. The existing COD convention is `cod`; stores may add gateways.
		 *
		 * @param string $payment        Payment gateway id, or empty when not chosen.
		 * @param float  $declared_value Goods value in store currency.
		 * @return array{enabled: bool, declared_value: float}
		 */
		private function resolve_insurance( string $payment, float $declared_value ): array {
			$enabled = false;

			if ( $this->supports_insurance() ) {
				$mode = $this->get_insurance_mode();
				$enabled = self::INSURANCE_ALWAYS === $mode;

				if ( self::INSURANCE_DELIVERY_PAYMENT === $mode ) {
					$enabled = $this->is_cod_gateway( $payment );
				}
			}

			return [
				'enabled' => $enabled,
				'declared_value' => $enabled ? $declared_value : 0.0,
			];
		}

		/**
		 * Whether a gateway takes the money when the recipient gets the parcel, by the site's list of such gateways
		 * (`woodev_shipping_insurance_cod_gateways`).
		 *
		 * @since 2.1.42
		 *
		 * @param string $payment Payment gateway id, or empty when not chosen.
		 * @return bool
		 */
		public function is_payment_on_receipt_gateway( string $payment ): bool {
			return $this->is_cod_gateway( $payment );
		}

		/**
		 * Whether a gateway is payment on receipt. The existing COD convention is `cod`; stores may add gateways.
		 *
		 * @since 2.1.20
		 *
		 * @param string $payment Payment gateway id, or empty when not chosen.
		 * @return bool
		 */
		private function is_cod_gateway( string $payment ): bool {

			if ( '' === $payment ) {
				return false;
			}

			/**
			 * Payment gateway ids treated as payment on receipt, for shipment insurance and the rate-cache key.
			 *
			 * @since 2.0.2
			 * @since 2.1.20 Also decides the `cod` flag of the rate-cache key.
			 *
			 * @param string[]        $gateways COD gateway ids (default: cod).
			 * @param Shipping_Method $method   Shipping method instance.
			 */
			$gateways = apply_filters( 'woodev_shipping_insurance_cod_gateways', [ 'cod' ], $this );

			return in_array( $payment, Fee_Payments::normalize( $gateways ), true );
		}

		/**
		 * The additional services this carrier offers — the carrier's declaration (#1145).
		 *
		 * Override it and return {@see Carrier_Service} objects (or the arrays {@see Carrier_Service::from_array()}
		 * reads). Declaring the list IS declaring support: a method that returns nothing (the default) has no
		 * «Дополнительные услуги» control, adds nothing to the quote or the export and leaves its rate-cache
		 * identity as it was.
		 *
		 * Called while the settings form is built, from the constructor — so the list must not depend on
		 * state that is set after `parent::__construct()`.
		 *
		 * @since 2.0.2
		 *
		 * @return array<int, Carrier_Service|array<string,mixed>>
		 */
		protected function declare_services(): array {
			return [];
		}

		/**
		 * The declared services, validated and keyed by code.
		 *
		 * @since 2.0.2
		 *
		 * @return array<string, Carrier_Service>
		 */
		public function get_services(): array {
			return Carrier_Service::normalize_list( $this->declare_services() );
		}

		/**
		 * Whether the carrier declared any additional service.
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		public function supports_services(): bool {
			return [] !== $this->get_services();
		}

		/**
		 * The services the merchant can pick in the method's settings (the declared ones that are not automatic).
		 *
		 * @since 2.0.2
		 *
		 * @return array<string, Carrier_Service>
		 */
		public function get_selectable_services(): array {
			return array_filter(
				$this->get_services(),
				static function ( Carrier_Service $service ): bool {
					return $service->is_selectable();
				}
			);
		}

		/**
		 * The codes the merchant ticked: the saved `services` list, cut down to the services that are still
		 * declared and selectable, in the carrier's declaration order. A code the carrier no longer offers, a
		 * value that is not a list and a duplicate all disappear — nothing is billed for what is not offered.
		 *
		 * @since 2.0.2
		 *
		 * @return string[]
		 */
		public function get_selected_service_codes(): array {
			$saved = Fee_Payments::normalize( $this->get_option( self::OPTION_SERVICES, [] ) );

			// array keys turn a numeric code into an int
			return array_map( 'strval', array_values( array_intersect( array_keys( $this->get_selectable_services() ), $saved ) ) );
		}

		/**
		 * The value of a service's parameter for a quote or an order; `null` when there is none to give.
		 *
		 * The default answers {@see Carrier_Service::SOURCE_DECLARED_VALUE} from `$subject['declared_value']`
		 * and nothing for {@see Carrier_Service::SOURCE_CUSTOM}: a carrier overrides this and computes its own
		 * (the number of boxes of a kind from `$subject['packed']`, say). For a selectable service `null` leaves
		 * the service out — a service that needs a value is never sent without one; for an automatic service
		 * `null` means «does not apply here».
		 *
		 * `$subject` holds: `context` (`package` or `order`), `package` (the package, or the order lines as
		 * the `contents` of one), `order` (the {@see \WC_Order}, or `null` for a quote), `items` (the shipment
		 * lines of a split order, or `null`), `packed` (the parcels, or `null`) and `declared_value` (float).
		 *
		 * ⚠ RATE CACHE: a quote's services enter the rate-cache key as RESOLVED here ({@see self::get_rate_cache_context()}),
		 * with `packed` = null. An override that reads any input beyond the package, the instance settings and the
		 * packing settings the key already covers (a global plugin setting, the state of a custom packing override)
		 * must add that input to the key through its own {@see self::get_rate_cache_context()} override — otherwise
		 * a change of it keeps serving the cached quote. A value derived from `packed` of the standard packers is
		 * covered: the package contents and the packing settings are in the key.
		 *
		 * @since 2.0.2
		 *
		 * @param Carrier_Service     $service The service.
		 * @param array<string,mixed> $subject What is being priced or exported (see above).
		 * @return int|float|string|null
		 */
		protected function resolve_service_parameter( Carrier_Service $service, array $subject ) {
			return Carrier_Service::SOURCE_DECLARED_VALUE === $service->get_parameter_source() ? (float) ( $subject['declared_value'] ?? 0.0 ) : null;
		}

		/**
		 * The services of a quote, ready for the carrier's rate request.
		 *
		 * The ticked services plus the automatic ones that apply, each as `code`, `name` and `parameter`
		 * (`null` for a service without one). Pass `$packed` — the parcels {@see self::rate_package()} received —
		 * when a service's parameter reads them. {@see self::resolve_services_for_order()} applies the same
		 * rule to an order, so what was quoted is what the export asks for.
		 *
		 * @since 2.0.2
		 *
		 * @param array                      $package WooCommerce shipping package.
		 * @param \Woodev_Packer_Result|null $packed  The packed parcels, or null.
		 * @return array<int, array{code: string, name: string, parameter: int|float|string|null}> Empty when nothing is chosen.
		 */
		public function resolve_services_for_package( array $package, ?\Woodev_Packer_Result $packed = null ): array {
			return $this->resolve_services(
				[
					'context'        => 'package',
					'package'        => $package,
					'order'          => null,
					'items'          => null,
					'packed'         => $packed,
					'declared_value' => Shipping_Helper::get_package_declared_value( $package ),
				]
			);
		}

		/**
		 * The services of an order, ready for the carrier's order export — what the customer was QUOTED.
		 *
		 * When the order's shipping line holds a quote snapshot ({@see self::META_QUOTED_SERVICES}) the snapshot
		 * wins: the same codes and parameters, however the instance settings have changed since. REFRESH POLICY:
		 * the snapshot is replaced only when the shipping line is — the admin order wizard re-quotes through the
		 * rate and so writes a new one; nothing else rewrites it. A split shipment keeps the snapshot's codes and
		 * frozen parameters but values a declared-value service from its own lines. An order WITHOUT a snapshot
		 * (placed before #1145) is resolved from the current settings by the same rule as the quote.
		 *
		 * Pass only this shipment's product lines for a split order; null means all shippable lines.
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order                     $order  Order being shipped.
		 * @param \WC_Order_Item_Product[]|null $items  Shipment lines, or null for all shippable lines.
		 * @param \Woodev_Packer_Result|null    $packed The packed parcels, or null.
		 * @return array<int, array{code: string, name: string, parameter: int|float|string|null}> Empty when nothing is chosen.
		 * @throws \UnexpectedValueException When the method takes shop-currency amounts and the order, placed in another
		 *                                   currency, keeps no exchange rate.
		 */
		public function resolve_services_for_order( \WC_Order $order, ?array $items = null, ?\Woodev_Packer_Result $packed = null ): array {

			if ( ! $this->supports_services() ) {
				return [];
			}

			$package = [ 'contents' => $this->exported_contents( $order, $items ) ];
			$subject = [
				'context'        => 'order',
				'package'        => $package,
				'order'          => $order,
				'items'          => $items,
				'packed'         => $packed,
				'declared_value' => Shipping_Helper::get_package_declared_value( $package ),
			];

			$quoted = $this->get_quoted_services( $order );

			// an order without a snapshot (placed before #1145, or by a rate that carried none) is resolved from the settings
			return null === $quoted ? $this->resolve_services( $subject ) : $this->apply_quoted_services( $quoted, $subject );
		}

		/**
		 * The services the order's shipping line was QUOTED with, or `null` when it holds no usable snapshot.
		 *
		 * Reads {@see self::META_QUOTED_SERVICES} from the order's shipping line of this method. A value that is
		 * not the JSON of a known `version` is treated as absent. The result is the same
		 * `code`/`name`/`parameter` shape as {@see self::resolve_services_for_package()}; an empty array is a real
		 * answer — «nothing was quoted».
		 *
		 * KNOWN LIMITATION — the FIRST matching line. An order holding several shipping lines of this method (a
		 * multi-package checkout) is read from the first one only: the framework keeps no link between a
		 * shipment/export and the order shipping line it belongs to (no line id, no package index — the export
		 * receives product lines, see {@see self::resolve_services_for_order()}), and every other per-line datum
		 * ({@see Shipping_Helper::get_order_shipping_item()}) takes the first line too. A carrier whose custom
		 * service parameters differ per package must therefore not rely on this snapshot for the second and later
		 * packages. Orders created by the admin order wizard hold exactly one shipping line, so they are not affected.
		 *
		 * @since 2.0.2
		 *
		 * @param \WC_Order $order The order.
		 * @return array<int, array{code: string, name: string, parameter: int|float|string|null}>|null
		 */
		public function get_quoted_services( \WC_Order $order ): ?array {

			$line = Shipping_Helper::get_order_shipping_item( $order, $this->get_id() );

			if ( null === $line ) {
				return null;
			}

			return self::decode_quoted_services( $line->get_meta( self::META_QUOTED_SERVICES, true ) );
		}

		/**
		 * The snapshot, applied to what is being exported.
		 *
		 * The snapshot decides WHICH services are asked for and freezes every parameter except one: the value of
		 * a service whose parameter is the declared value follows the lines being shipped, so a partial shipment
		 * of a split order covers only its own goods (as the export has always valued it). Nothing the merchant
		 * changes in the settings after the order was placed moves a code or a frozen parameter.
		 *
		 * @param array<int, array<string,mixed>> $quoted  The snapshot (`code`, `name`, `parameter` entries).
		 * @param array<string,mixed>             $subject See {@see self::resolve_service_parameter()}.
		 * @return array<int, array{code: string, name: string, parameter: int|float|string|null}>
		 */
		private function apply_quoted_services( array $quoted, array $subject ): array {

			// a whole order keeps the quoted value, unless the quote may have been made in the buyer's currency
			if ( null === $subject['items'] && ! $this->exports_converted_amounts( $subject['order'] ) ) {
				return $quoted;
			}

			$declared = $this->get_services();

			foreach ( $quoted as $index => $entry ) {

				$service = $declared[ $entry['code'] ] ?? null;

				if ( $service instanceof Carrier_Service && $service->has_parameter() && Carrier_Service::SOURCE_DECLARED_VALUE === $service->get_parameter_source() ) {
					$quoted[ $index ]['parameter'] = (float) $subject['declared_value'];
				}
			}

			return $quoted;
		}

		/**
		 * The snapshot as stored on the shipping line.
		 *
		 * @param array<int, array{code: string, name: string, parameter: int|float|string|null}> $services The resolved quote.
		 * @return string
		 */
		private static function encode_quoted_services( array $services ): string {
			return (string) wp_json_encode(
				[
					'version'  => 1,
					'services' => array_values( $services ),
				]
			);
		}

		/**
		 * Reads a stored snapshot; `null` when it is not one this version understands.
		 *
		 * @param mixed $stored The meta value.
		 * @return array<int, array{code: string, name: string, parameter: int|float|string|null}>|null
		 */
		private static function decode_quoted_services( $stored ): ?array {

			$data = is_string( $stored ) && '' !== $stored ? json_decode( $stored, true ) : null;

			if ( ! is_array( $data ) || 1 !== ( $data['version'] ?? null ) || ! is_array( $data['services'] ?? null ) ) {
				return null;
			}

			$services = [];

			foreach ( $data['services'] as $entry ) {

				if ( ! is_array( $entry ) || ! is_string( $entry['code'] ?? null ) || '' === trim( $entry['code'] ) ) {
					continue;
				}

				$services[] = [
					'code'      => trim( $entry['code'] ),
					'name'      => is_string( $entry['name'] ?? null ) ? $entry['name'] : trim( $entry['code'] ),
					'parameter' => self::scalar_parameter( $entry['parameter'] ?? null ),
				];
			}

			return $services;
		}

		/**
		 * Shared quote/order decision for the additional services.
		 *
		 * @param array<string,mixed> $subject See {@see self::resolve_service_parameter()}.
		 * @return array<int, array{code: string, name: string, parameter: int|float|string|null}>
		 */
		private function resolve_services( array $subject ): array {

			$services = $this->get_services();

			if ( [] === $services ) {
				return [];
			}

			$selected = $this->get_selected_service_codes();
			$resolved = [];

			foreach ( $services as $service ) {

				// the array key of a numeric code is an int, so the code is read off the service
				$code = $service->get_code();

				if ( $service->is_selectable() ? ! in_array( $code, $selected, true ) : ! $service->has_parameter() ) {
					continue;
				}

				$parameter = null;

				if ( $service->has_parameter() ) {

					$parameter = self::scalar_parameter( $this->resolve_service_parameter( $service, $subject ) );

					if ( null === $parameter ) {
						continue;
					}
				}

				$resolved[] = [
					'code'      => $code,
					'name'      => $service->get_name(),
					'parameter' => $parameter,
				];
			}

			/**
			 * The additional services of a quote or an order, before they reach the carrier.
			 *
			 * Lets a plugin add or drop an entry — a service whose presence only the plugin can tell. An entry
			 * is `[ 'code' => string, 'name' => string, 'parameter' => int|float|string|null ]`; an entry
			 * without a code is discarded and a return that is not an array keeps the list as built.
			 *
			 * @since 2.0.2
			 *
			 * @param array<int, array<string,mixed>> $resolved The services.
			 * @param Shipping_Method                 $method   Shipping method instance.
			 * @param array<string,mixed>             $subject  What is being priced or exported — see {@see self::resolve_service_parameter()}.
			 */
			$filtered = apply_filters( 'woodev_shipping_resolved_services', $resolved, $this, $subject );

			if ( ! is_array( $filtered ) ) {
				return $resolved;
			}

			$clean = [];

			foreach ( $filtered as $entry ) {

				if ( ! is_array( $entry ) || ! is_string( $entry['code'] ?? null ) || '' === trim( $entry['code'] ) ) {
					continue;
				}

				$clean[] = [
					'code'      => trim( $entry['code'] ),
					'name'      => is_string( $entry['name'] ?? null ) ? $entry['name'] : trim( $entry['code'] ),
					'parameter' => self::scalar_parameter( $entry['parameter'] ?? null ),
				];
			}

			return $clean;
		}

		/**
		 * A service parameter that can travel: an int, a finite float, a non-empty string — anything else is `null`.
		 *
		 * @param mixed $value The computed value.
		 * @return int|float|string|null
		 */
		private static function scalar_parameter( $value ) {

			if ( is_int( $value ) || ( is_float( $value ) && is_finite( $value ) ) ) {
				return $value;
			}

			return is_string( $value ) && '' !== trim( $value ) ? trim( $value ) : null;
		}

		/**
		 * Determines whether this method has declared support for a declared (customs/parcel)
		 * value.
		 *
		 * Named predicate over {@see self::FEATURE_DECLARED_VALUE}. Same backward-safety rule
		 * as {@see self::supports_cod()}: declares intent only, never gates or removes
		 * framework behaviour by itself, and a method that never opts in returns `false`
		 * unchanged.
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		public function supports_declared_value(): bool {
			return $this->supports( self::FEATURE_DECLARED_VALUE );
		}

		/**
		 * Whether this method's price ALWAYS depends on the payment method (e.g. a cash-on-delivery commission).
		 *
		 * Declared on the CLASS, not through {@see self::add_support()}: the answer is needed before any
		 * instance exists. On a cold request WooCommerce collects the cart's packages — and so decides whether
		 * the chosen payment method travels with them — BEFORE `woocommerce_shipping_methods` constructs the
		 * methods (gotcha `cart-and-checkout-share-one-shipping-rate-cache-entry`), so an instance-level
		 * `supports` list is not yet there to read. {@see Fee_Payments::declare_payment_dependent_price()} asks
		 * the plugin's method classes this once, at `Shipping_Plugin::add_hooks()`.
		 *
		 * A carrier that returns `true` gets the payment-change recalculation for EVERY instance of its method,
		 * with no saved `fee_payments` or insurance setting and no registry write. The default `false` changes
		 * nothing for any other method.
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		public static function declares_payment_dependent_price(): bool {
			return false;
		}

		/**
		 * Whether this carrier can collect a delivery-only payment from the recipient — «доставка при получении»
		 * (#1475): the buyer pays online for the goods, the carrier takes the delivery price on receipt.
		 *
		 * Declared on the CLASS, exactly like {@see self::declares_payment_dependent_price()} and for the same
		 * reason: the answer is needed before any instance exists. {@see Delivery_On_Receipt::declare_carriers()}
		 * asks the plugin's method classes this once, at `Shipping_Plugin::add_hooks()`; a payment gateway offers
		 * the option only while some class answers `true`.
		 *
		 * A carrier that returns `true` exports the amount of {@see Delivery_On_Receipt::due()} as «collect this
		 * from the recipient». The default `false` changes nothing for any other method.
		 *
		 * @since 2.1.54
		 *
		 * @return bool
		 */
		public static function declares_delivery_on_receipt(): bool {
			return false;
		}

		/**
		 * Whether the delivery price of THIS package can be collected on receipt. The default is the class's answer;
		 * a carrier narrows it by what the package tells it — the destination country, the contract, the tariff.
		 *
		 * @since 2.1.54
		 *
		 * @param array $package WooCommerce shipping package.
		 * @return bool
		 */
		public function can_collect_delivery_on_receipt( array $package ): bool {
			return static::declares_delivery_on_receipt();
		}

		/**
		 * Adds support for the named feature or features.
		 *
		 * @since 1.5.0
		 * @since 2.0.2 Rebuilds the settings form when the feature is one that shapes it, so a
		 *              declaration made after construction reaches the merchant's screen (#813).
		 * @since 2.0.2 #815: reports a call made while `$this->id` is still empty via
		 *              `_doing_it_wrong()`, naming the correct order. The action below still
		 *              fires under the empty id either way — that stays the current contract,
		 *              queuing it was rejected on the card as a behaviour change no one asked for.
		 *
		 * @param string|string[] $feature the feature name or names supported by this shipping method
		 */
		public function add_support( $feature ) {

			/*
			 * `$this->id` is assigned by `Shipping_Method::__construct()`, not by this method, so
			 * a subclass calling `add_support()` from its OWN constructor before chaining to
			 * `parent::__construct()` runs this with `get_id()` still `''`. The action below then
			 * fires as `woodev_shipping_method__supports_<feature>` — a name with no id segment,
			 * shared by every shipping method that declares a feature in this order (#815).
			 *
			 * Both documented orders are unaffected: `add_support()` after `parent::__construct()`
			 * runs with the id already set, and `$this->supports = [ ... ]` before the constructor
			 * never reaches this method at all.
			 */
			if ( '' === $this->get_id() && defined( 'WP_DEBUG' ) && WP_DEBUG ) {

				_doing_it_wrong(
					self::class . '::add_support',
					sprintf(
						'%s called add_support() before $this->id was set, so the action below fires ' .
						'as "woodev_shipping_method__supports_*" -- a name with no id segment, shared ' .
						'by every shipping method declaring a feature in this order. Call add_support() ' .
						'after parent::__construct(), or set $this->supports = [ ... ] before it instead.',
						esc_html( get_class( $this ) )
					),
					'2.0.2'
				);
			}

			if ( ! is_array( $feature ) ) {
				$feature = [ $feature ];
			}

			$reshapes_form = false;

			foreach ( $feature as $name ) {

				// add support for feature if it's not already declared
				if ( ! in_array( $name, $this->supports ) ) {

					$this->supports[] = $name;

					if ( in_array( $name, self::FORM_SHAPING_FEATURES, true ) ) {
						$reshapes_form = true;
					}

					/**
					 * Shipping Method Add Support Action.
					 *
					 * Fired when declaring support for a specific method feature.
					 * Allows other actors (including ourselves) to take action when support is declared.
					 *
					 * @since 1.0.0
					 *
					 * @param Shipping_Method $instance instance
					 * @param string $name of supported feature being added
					 */
					do_action( 'woodev_shipping_method_' . $this->get_id() . '_supports_' . str_replace( '-', '_', $name ), $this, $name );
				}
			}

			$this->supports = array_values( $this->supports );

			/*
			 * Rebuild the settings form when the declaration just made changes what it contains.
			 *
			 * `init_form_fields()` runs INSIDE the constructor, so a feature declared after
			 * construction — which is the path the former v1 `docs/shipping-method.md` recommends, in those
			 * words, for FEATURE_SHIPPING_CLASSES — arrived too late to be seen by it. Measured
			 * on the rig (#813), with a subclass declaring the feature ONLY this way:
			 *
			 *   supports_box_packing()      -> TRUE    `packing_algorithm` control -> ABSENT
			 *   supports_shipping_classes() -> TRUE    `shipping_class_id` control -> ABSENT
			 *
			 * so the flag read back true while the merchant had no control to set, and the only
			 * thing standing between the two was this rebuild: a manual `init_form_fields()` on
			 * the same object produced the control immediately.
			 *
			 * The guard is `instance_form_fields` being non-empty, which means "the constructor
			 * has already built the form once". A subclass calling `add_support()` BEFORE
			 * `parent::__construct()` therefore skips the rebuild and is unaffected — the
			 * constructor is about to build the form with the feature already declared. (That
			 * ordering has its own wart, reported above rather than fixed here: `get_id()` is
			 * still empty up there, so the action fires under a nameless hook. #815.)
			 *
			 * `init_form_fields()` builds from scratch, so re-running it is idempotent; it
			 * re-applies the `woodev_shipping_method_{id}_form_fields` filter, which is fine for
			 * a filter that is a function of its input and is the only reason this is gated on
			 * the two features that actually shape the form rather than run on every call.
			 *
			 * Reading settings stays correct without touching `instance_settings`:
			 * `WC_Shipping_Method::get_instance_option()` falls back to the field's own default
			 * for a key that is not in the saved array (verified against WooCommerce 11.1.0).
			 */
			if ( $reshapes_form && ! empty( $this->instance_form_fields ) ) {

				if ( $this->building_form_fields ) {
					// Declared from inside the form-fields filter: the pass in flight is about
					// to assign its own array over anything built here, so let it redo itself
					// once it has. See the comment at the end of init_form_fields().
					$this->pending_form_rebuild = true;
				} else {
					$this->init_form_fields();
				}
			}
		}
	}

endif;
