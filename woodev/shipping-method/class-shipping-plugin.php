<?php
/**
 * Woodev Shipping Plugin
 *
 * Base plugin class for WooCommerce shipping plugins.
 * Provides infrastructure for shipping methods, pickup points, checkout integration,
 * order export, tracking, webhooks, and admin functionality.
 *
 * @since 1.5.0
 */

namespace Woodev\Framework\Shipping;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( '\\Woodev\\Framework\\Shipping\\Shipping_Plugin' ) ) :

	abstract class Shipping_Plugin extends \Woodev\Framework\Woocommerce_Plugin {

		/**
		 * @var string shipping-package key listing the plugin ids hiding their carriers on the cart page (part of the rate-cache hash)
		 */
		private const CART_PAGE_PACKAGE_KEY = 'woodev_hidden_on_cart';

		/**
		 * @var string id of the «Автоэкспорт» card of the «Выгрузка заказов» section — a carrier group may not reuse it
		 */
		private const EXPORT_AUTO_GROUP_ID = 'auto-export';

		/**
		 * @var string id of the «Документы для печати» card (the carrier's {@see self::get_export_section_setting_ids()} fields; the id stays `labels` — it is the card's key on the page, not a title)
		 */
		private const EXPORT_LABELS_GROUP_ID = 'labels';

		/**
		 * @var string id of the «Статусы доставки» card
		 */
		private const EXPORT_DELIVERY_GROUP_ID = 'delivery-status';

		/**
		 * @var array optional associative array of shipping method id
		 */
		private array $methods = [];

		/**
		 * @var array supported feature flags
		 */
		private array $supports = [];

		/**
		 * @var array accepted currency codes
		 */
		private array $currencies = [];

		/**
		 * @var array accepted country codes
		 */
		private array $countries = [];

		/**
		 * @var string|null integration class name
		 */
		private ?string $integration_class = null;

		/**
		 * @var Map\Map_Provider_Registry|null lazily-built map-provider registry
		 */
		private ?Map\Map_Provider_Registry $map_provider_registry = null;

		/**
		 * @var Location\Location_Service|null lazily-built location service façade
		 */
		private ?Location\Location_Service $location_service = null;

		/**
		 * @var Settings\Export_Settings|null lazily-built «Выгрузка заказов» settings of this carrier (#1007)
		 */
		private ?Settings\Export_Settings $export_settings = null;

		/**
		 * @var Settings\Packaging_Settings|null carrier packing choices
		 */
		private ?Settings\Packaging_Settings $packaging_settings = null;

		/**
		 * @var Settings\Advanced_Settings|null lazily-built «Дополнительно» settings of this carrier: logging, hide on cart
		 */
		private ?Settings\Advanced_Settings $advanced_settings = null;

		/**
		 * @var bool whether the fleet-wide order-item meta filters have been registered
		 */
		private static bool $order_item_meta_filters_registered = false;

		/**
		 * @var array<string,string[]> carrier method id => item-meta keys hidden by that method
		 */
		private static array $hidden_order_item_meta_keys_by_method = [];

		/**
		 * @var string[] order-item meta keys hidden by any registered carrier method
		 */
		private static array $hidden_order_item_meta_keys = [];

		/**
		 * @var bool whether the fleet-wide chosen-method filter has been registered
		 */
		private static bool $chosen_method_filter_registered = false;

		/**
		 * @var array<string,true> method ids of every framework carrier plugin in this process, as keys
		 */
		private static array $carrier_method_ids = [];

		/**
		 * Initializes the shipping plugin.
		 *
		 * @since 1.5.0
		 *
		 * @param string $id plugin id
		 * @param string $version plugin version
		 * @param array  $args {
		 *      Plugin configuration arguments.
		 *
		 *     @type string[] $supports          Plugin-scoped feature flags consumed by the host plugin (no framework-side consumer yet)
		 *     @type string[] $currencies         Accepted currency codes
		 *     @type string[] $countries          Accepted country codes
		 *     @type string   $integration_class  WC_Integration class name for settings
		 *     @type string   $map_provider       Map provider id, e.g. 'yandex'
		 * }
		 */
		public function __construct( string $id, string $version, array $args = [] ) {

			parent::__construct( $id, $version, $args );

			$args = wp_parse_args(
				$args,
				[
					'supports'   => [],
					'currencies' => [],
					'countries'  => [],
				]
			);

			$this->supports   = (array) $args['supports'];
			$this->currencies = (array) $args['currencies'];
			$this->countries  = (array) $args['countries'];

			$this->includes();
			$this->add_hooks();
		}

		/**
		 * Builds the shipping REST API handler.
		 *
		 * Mirrors {@see \Woodev_Payment_Gateway_Plugin::init_rest_api_handler()}: the
		 * shipping module ships its own REST bootstrap whose namespace is the plugin's
		 * id-dasherized slug and whose controllers are host-supplied (none by default),
		 * so the framework mints no installed-site REST namespace literal.
		 *
		 * @since 1.5.0
		 *
		 * @see \Woodev_Plugin::init_rest_api_handler()
		 */
		protected function init_rest_api_handler() {

			require_once $this->get_shipping_framework_path() . '/rest-api/class-shipping-rest-api.php';

			$this->rest_api_handler = new Rest_Api\Shipping_REST_API( $this );
		}

		/**
		 * Gets the shipping method class names for this plugin.
		 *
		 * @since 1.5.0
		 *
		 * @return class-string<Shipping_Method>[]
		 */
		abstract protected function get_shipping_method_classes(): array;

		/**
		 * Gets the carrier API instance.
		 * This is a stub method which must be overridden
		 *
		 * @return null|Api\Shipping_API
		 * @since 1.5.0
		 */
		abstract public function get_api(): ?Api\Shipping_API;

		/**
		 * Includes required framework files.
		 *
		 * @since 1.5.0
		 */
		private function includes(): void {

			$path = $this->get_shipping_framework_path();

			// exceptions
			require_once $path . '/exceptions/class-shipping-exception.php';

			// helper
			require_once $path . '/class-shipping-helper.php';

			// API interfaces + base
			require_once $path . '/api/interface-shipping-api.php';
			require_once $path . '/api/class-abstract-shipping-api.php';

			// base shipping method and specializations
			require_once $path . '/class-shipping-rate.php';
			require_once $path . '/class-shipping-rate-cache.php';
			// «fee only for chosen payment methods» (#1144): the method's feature reads it, so it loads first
			require_once $path . '/class-fee-payments.php';
			// «доставка при получении» (#1475): a payment plugin reaches the same class through the class-map autoloader
			require_once $path . '/class-delivery-on-receipt.php';
			require_once $path . '/class-delivery-on-receipt-display.php';
			// the licence gate (#1270): the method's calculate_shipping() and the shipment handler both ask it
			require_once $path . '/class-license-gate.php';
			require_once $path . '/class-order-amount.php';
			require_once $path . '/class-shop-currency.php';
			require_once $path . '/class-rate-failure-recovery.php';
			// additional carrier services (#1145): the method's declaration seam builds them
			require_once $path . '/class-carrier-service.php';
			require_once $path . '/class-instance-field-conditions.php';
			require_once $path . '/class-shipping-method.php';
			require_once $path . '/class-shipping-method-courier.php';
			require_once $path . '/class-shipping-method-pickup.php';
			require_once $path . '/class-shipping-method-postal.php';

			// settings
			require_once $path . '/settings/class-shipping-integration.php';

			// settings tools (card #598/#600: the settings-tab "tools" tab framework)
			require_once $path . '/settings/class-tool-result.php';
			require_once $path . '/settings/class-shipping-tool.php';
			require_once $path . '/settings/class-shipping-tools-registry.php';

			// «Доставка» tab registrar (Task 4; issue #362): the tab + «Поля»/«Карта»
			// stub handlers it composes with the location layer's handler. Required
			// unconditionally, same reasoning as the location-provider block below —
			// the registrar stays inert until declare_shipping_plugin() is called.
			require_once $path . '/checkout/class-checkout-field-environment.php';
			require_once $path . '/checkout/class-checkout-field-settings.php';
			// Checkout field policy (Task 6; issue #362): applies the «Поля» settings to
			// the real checkout via woocommerce_get_country_locale + woocommerce_checkout_fields.
			// Required unconditionally, same reasoning as the tab registrar above — it stays
			// inert until Shipping_Settings_Tab::register() boots it.
			require_once $path . '/checkout/class-checkout-field-policy.php';
			require_once $path . '/pickup/class-pickup-map-settings.php';
			require_once $path . '/settings/class-default-dimensions-settings.php';
			require_once $path . '/settings/class-boxes-settings.php';
			require_once $path . '/settings/class-packaging-settings.php';
			require_once $path . '/class-packaging.php';
			require_once $path . '/settings/class-shipping-settings-tab.php';
			require_once $path . '/settings/class-export-settings.php';
			require_once $path . '/settings/class-advanced-settings.php';
			require_once $path . '/settings/class-status-sync-tool.php';

			// checkout field definitions + presets
			require_once $path . '/checkout/class-field.php';
			require_once $path . '/checkout/class-checkout-condition.php';
			require_once $path . '/checkout/class-checkout-config.php';
			require_once $path . '/checkout/class-phone-mask-patterns.php';
			require_once $path . '/checkout/presets/class-dependent-select.php';
			require_once $path . '/checkout/presets/class-pickup-field.php';

			// pickup-point map provider interface + registry (no default provider ships)
			require_once $path . '/map/interface-map-provider.php';
			require_once $path . '/map/class-map-provider-registry.php';
			require_once $path . '/map/class-embedded-map-provider.php';
			require_once $path . '/map/class-yandex-map-provider.php';

			// location provider layer (Tasks 1-5): neutral record/key/scope, provider
			// contract, the registry with its activation gate + store setting, the dual
			// customer-location store, and the mandatory per-plugin adapter contract +
			// its lazy session-cached resolution. The registry itself stays completely
			// inert until a plugin declares need (see add_hooks() below) — loading
			// these files unconditionally costs nothing, the same way
			// map/interface-map-provider.php above is always loaded even though no
			// default map provider ships.
			require_once $path . '/location/class-locality-key.php';
			require_once $path . '/location/class-location-record.php';
			require_once $path . '/location/class-location-scope.php';
			require_once $path . '/location/class-location-provider-exception.php';
			require_once $path . '/location/interface-location-provider.php';
			require_once $path . '/location/abstract-location-provider.php';
			require_once $path . '/location/class-location-settings.php';
			require_once $path . '/location/class-location-provider-registry.php';
			require_once $path . '/location/class-customer-location-store.php';
			require_once $path . '/location/interface-location-adapter.php';
			require_once $path . '/location/class-location-resolution-cache.php';
			require_once $path . '/location/class-location-service.php';

			// #1381: the per-key session merge the location store and the pickup selection map write
			// through on WooCommerce < 11.4. Loaded unconditionally; inert until one of them touches a key.
			require_once $path . '/class-session-key-merger.php';

			// #1176: the city limit of a method (and of WooCommerce's own «Самовывоз»). The decision, the instance-form
			// control, and the store-wide hooks on core's method. Loaded unconditionally; inert until a method asks.
			require_once $path . '/location/class-city-limit.php';
			require_once $path . '/location/class-city-limit-form.php';
			require_once $path . '/location/class-core-pickup-city-limit.php';

			// popular settlements (default-locality suggestion + staleness verification)
			require_once $path . '/location/class-popular-settlement-entry.php';
			require_once $path . '/location/class-popular-settlement-store.php';
			require_once $path . '/location/class-popular-settlements-tools.php';
			require_once $path . '/location/class-popular-settlement-verification.php';
			require_once $path . '/location/class-popular-settlement-verifier.php';

			// Task 7: the bundled DaData provider — the registry's own
			// bundled_provider_classes() class_exists()-guards its FQCN, so this
			// require can sit anywhere before init/collect() (as long as it is
			// loaded at all); kept adjacent to the rest of the location block.
			require_once $path . '/location/providers/class-dadata-api-request.php';
			require_once $path . '/location/providers/class-dadata-api-response.php';
			require_once $path . '/location/providers/class-dadata-api-client.php';
			require_once $path . '/location/providers/class-dadata-provider.php';

			// pickup models
			require_once $path . '/pickup/class-pickup-schedule.php';
			require_once $path . '/pickup/class-pickup-point.php';

			// pickup selection engine (SP-5): scope + query + constraint checking, the
			// handler that composes them, and the address-target value object the
			// checkout side of pickup selection reads.
			require_once $path . '/pickup/interface-selection-scope.php';
			require_once $path . '/pickup/class-provider-selection-scope.php';
			require_once $path . '/pickup/interface-point-source.php';
			require_once $path . '/pickup/interface-location-aware-point-source.php';
			require_once $path . '/pickup/abstract-bulk-point-source.php';
			require_once $path . '/pickup/class-point-query.php';
			require_once $path . '/pickup/class-constraint-checker.php';
			require_once $path . '/pickup/class-selection-result.php';
			require_once $path . '/pickup/class-pickup-selection-service.php';
			require_once $path . '/pickup/class-store-api-pickup.php';
			require_once $path . '/pickup/class-pickup-selection.php';
			require_once $path . '/pickup/class-address-target.php';
			require_once $path . '/pickup/class-pickup-handler.php';

			// checkout fields + handler backbone
			require_once $path . '/checkout/class-checkout-fields.php';
			require_once $path . '/checkout/class-foreign-currency-payments.php';
			require_once $path . '/checkout/class-checkout-handler.php';

			// SP-11 C-1 (#1087): the Checkout Blocks locality chooser. Its integration implements
			// WooCommerce Blocks' own interface, so it is loaded only where that exists — a store
			// without Blocks simply has no chooser (the registrar degrades the same way).
			require_once $path . '/checkout/blocks/class-locality-blocks.php';
			if ( interface_exists( '\\Automattic\\WooCommerce\\Blocks\\Integrations\\IntegrationInterface' ) ) {
				require_once $path . '/checkout/blocks/class-locality-blocks-integration.php';
			}

			// SP-11 C-2b (#1089): which checkout surface a page renders (asked by the field layer and
			// the pickup mount alike), and the Checkout Blocks pickup-point button — its integration
			// is gated on WooCommerce Blocks' interface the same way.
			require_once $path . '/checkout/blocks/class-checkout-surface.php';
			require_once $path . '/checkout/blocks/class-pickup-blocks.php';
			if ( interface_exists( '\\Automattic\\WooCommerce\\Blocks\\Integrations\\IntegrationInterface' ) ) {
				require_once $path . '/checkout/blocks/class-pickup-blocks-integration.php';
			}

			require_once $path . '/checkout/class-checkout-parent-block-notice.php';

			// #1144: the Checkout block's «payment method changed» trigger; gated on Blocks' interface like the two above
			if ( interface_exists( '\\Automattic\\WooCommerce\\Blocks\\Integrations\\IntegrationInterface' ) ) {
				require_once $path . '/checkout/blocks/class-fee-payments-blocks-integration.php';
			}

			// order meta handler + abstract shipment/tracking/webhook handlers
			require_once $path . '/order/class-shipping-order-handler.php';
			require_once $path . '/order/class-document-result.php';
			require_once $path . '/order/interface-document-source.php';
			require_once $path . '/order/interface-bulk-document-source.php';
			require_once $path . '/order/interface-document-type-declarations.php';
			require_once $path . '/order/class-action-result.php';
			require_once $path . '/order/class-order-lock.php';
			require_once $path . '/order/class-export-retry.php';
			require_once $path . '/order/class-carrier-cancel.php';
			require_once $path . '/order/class-shipment-cancellation.php';
			require_once $path . '/order/class-shipment-fingerprint.php';
			require_once $path . '/order/class-export-queue.php';
			require_once $path . '/order/class-order-automation.php';
			require_once $path . '/order/class-carrier-order-line.php';
			require_once $path . '/order/class-carrier-order-lines.php';
			require_once $path . '/order/class-order-currency.php';
			require_once $path . '/order/abstract-shipment-handler.php';
			require_once $path . '/order/abstract-tracking-handler.php';
			require_once $path . '/order/abstract-webhook-handler.php';

			// canonical delivery-status enum (SP-10 increment 2, spec D4)
			require_once $path . '/order/class-delivery-status.php';
			require_once $path . '/order/class-delivery-status-log.php';
			require_once $path . '/order/class-delivery-status-events.php';
			require_once $path . '/order/class-delivery-status-watcher.php';

			// What a buyer can follow: the parcel value object (read by Orders_Provider::get_tracking_shipments() and the
			// emails below) and the tracking block under the order details, hooked once for every carrier plugin (#1575).
			require_once $path . '/order/class-tracking-shipment.php';
			require_once $path . '/order/class-buyer-tracking.php';
			Order\Buyer_Tracking::instance();
			require_once $path . '/order/class-buyer-pickup-point.php';
			Order\Buyer_Pickup_Point::instance();

			// Status-driven customer notifications use WooCommerce's own Email settings registry.
			require_once $path . '/email/class-delivery-status-emails.php';
			if ( class_exists( '\\WC_Email' ) ) {
				require_once $path . '/email/class-delivery-status-email.php';
			}
			Email\Delivery_Status_Emails::instance();
			// Publishes `woodev_shipping_delivery_status_changed` when a carrier's status meta (or the framework's
			// cancellation marker) changes, so carriers need no notify code of their own.
			Order\Delivery_Status_Watcher::instance()->register();

			// Carrier-neutral shipment facts (cost, delivery date, delivery issue, courier): a carrier hands them to
			// Shipment_Facts_Events::record(); the «attention» row flag below reads what a real change left on the order (#1205).
			require_once $path . '/order/class-shipment-facts.php';
			require_once $path . '/order/class-shipment-facts-events.php';
			require_once $path . '/order/class-shipment-facts-flag.php';
			Order\Shipment_Facts_Flag::register();

			// The merchant's «Статус доставленного заказа»: set once the canonical state becomes «delivered».
			require_once $path . '/order/class-delivered-order-status.php';
			Order\Delivered_Order_Status::register();

			// The merchant's «Статус отменённого заказа»: set once the carrier reports the shipment cancelled (#1203).
			require_once $path . '/order/class-cancelled-order-status.php';
			Order\Cancelled_Order_Status::register();

			// delivery-status sync freshness — the last-updated/next-update seam (SP-10
			// spec D9, #828)
			require_once $path . '/order/class-delivery-sync-status.php';

			// admin bootstrap + order admin handler
			require_once $path . '/admin/class-shipping-admin.php';
			require_once $path . '/admin/class-shipping-admin-order.php';

			// shipping orders registry (SP-10 increment 1): carrier descriptor, the
			// registry aggregator, and the HPOS-safe scope query. Required unconditionally,
			// same reasoning as the location-provider block above — the registry stays
			// inert until a carrier plugin calls register_provider().
			require_once $path . '/admin/orders/class-orders-provider.php';
			require_once $path . '/admin/orders/class-orders-registry.php';
			require_once $path . '/admin/orders/class-shipment-freshness.php';
			require_once $path . '/admin/orders/class-export-queue-notice.php';
			// The carrier marker contract (#967): loaded with the registry it reads providers from.
			require_once $path . '/order/class-order-marker.php';
			require_once $path . '/order/class-unchosen-carrier-cleaner.php';
			require_once $path . '/admin/orders/class-orders-query.php';
			require_once $path . '/admin/orders/class-orders-id-resolver.php';
			require_once $path . '/admin/orders/class-order-edit-lock.php';
			// the typed input an extra order action may declare (#1180): read by Order_Actions
			require_once $path . '/admin/orders/class-order-action-fields.php';
			require_once $path . '/admin/orders/class-order-actions.php';
			// the badges a carrier hangs under a row's tracking number (s164): read by Order_Row_Builder
			require_once $path . '/admin/orders/class-order-row-flags.php';
			require_once $path . '/admin/orders/class-order-row-builder.php';
			// the page-level actions above the orders table and their dialogs (s164)
			require_once $path . '/admin/orders/class-toolbar-actions.php';
			// the delivery analytics tab's aggregates, report and cache (#711)
			require_once $path . '/admin/orders/class-analytics-aggregator.php';
			require_once $path . '/admin/orders/class-analytics-query.php';
			require_once $path . '/admin/orders/class-analytics-report.php';
			require_once $path . '/admin/orders/class-analytics-cache.php';

			// admin order wizard (#710): the create / update / load service and its payload check (#968)
			require_once $path . '/admin/orders/interface-delivery-entry.php';
			require_once $path . '/admin/orders/class-carrier-field-set.php';
			require_once $path . '/admin/orders/class-order-payload-validator.php';
			require_once $path . '/admin/orders/class-order-editor.php';
			// admin order wizard (#710): rates for a hand-built package, and its route (#965)
			require_once $path . '/admin/orders/class-admin-rate-calculator.php';

			// REST API (§8 checkout classes' server-side counterparts)
			require_once $path . '/rest-api/class-shipping-rest-api.php';
			require_once $path . '/rest-api/class-field-source-controller.php';
			require_once $path . '/rest-api/class-location-controller.php';
			require_once $path . '/rest-api/class-guest-access-check.php';
			require_once $path . '/rest-api/class-pickup-controller.php';
			require_once $path . '/rest-api/class-orders-controller.php';
			require_once $path . '/rest-api/class-document-controller.php';
			require_once $path . '/rest-api/class-toolbar-controller.php';
			require_once $path . '/rest-api/class-analytics-controller.php';
			require_once $path . '/rest-api/class-order-editor-controller.php';
			require_once $path . '/rest-api/class-rates-controller.php';
		}

		/**
		 * Adds action and filter hooks.
		 *
		 * @since 1.5.0
		 */
		private function add_hooks(): void {

			self::register_order_item_meta_filters( $this->get_valid_shipping_method_classes() );
			self::register_chosen_method_filter( $this->get_valid_shipping_method_classes() );

			Checkout\Checkout_Parent_Block_Notice::register( $this );

			// «fee only for chosen payment methods» (#1144): one fleet-wide wiring, inert until a method instance uses it
			Fee_Payments::register();
			Fee_Payments::declare_payment_dependent_price( $this->get_valid_shipping_method_classes() );

			// «доставка при получении» (#1475): inert until a method class declares it and a gateway has the switch on
			Delivery_On_Receipt::register();
			Delivery_On_Receipt::declare_carriers( $this->get_valid_shipping_method_classes() );

			// a licence flip must recalculate the rates WooCommerce cached in the session (#1270)
			License_Gate::track_license_state( $this );

			// the order amount after the coupon discounts rides on the package, so a moved discount is a new package hash (#1722)
			Order_Amount::register();

			// a failed carrier call must not leave its shortened rate list in the session (#2121)
			Rate_Failure_Recovery::register();

			// register shipping methods with WooCommerce
			add_filter( 'woocommerce_shipping_methods', [ $this, 'register_shipping_methods' ] );

			// #68: the admin hint of hidden methods is shown per plugin, while THAT plugin's debug mode is on — a
			// session-cached reason is rendered in a request where no method of this plugin has run.
			Shipping_Method::register_hidden_reason_plugin( $this );

			// «Не показывать на странице корзины»: the cart page's packages are marked, and a marked package's rates lose
			// this carrier's own — see hide_rates_on_cart_page() for why the mark is what makes it cache-safe.
			add_filter( 'woocommerce_cart_shipping_packages', [ $this, 'mark_cart_page_packages' ] );
			add_filter( 'woocommerce_package_rates', [ $this, 'hide_rates_on_cart_page' ], 10, 2 );

			// render the method description (and whatever a plugin adds via the filter)
			// under the rate on the order form. This is the CLASSIC form's only seam for
			// it — WooCommerce's own template prints the label and nothing else. The
			// block form reads the same text off the WC_Shipping_Rate instead, which
			// Shipping_Method::apply_rate_attributes() fills in.
			add_action( 'woocommerce_after_shipping_rate', [ $this, 'render_rate_additional_info' ], 10, 2 );

			// …and the card styling for it. Every shipping plugin of the process hooks this
			// with the same handle, so WordPress prints the one stylesheet once.
			add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_additional_info_styles' ] );
			add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_instance_form_script' ] );

			// register WC_Integration if configured
			if ( $this->get_integration_handler() instanceof Settings\Shipping_Integration ) {
				add_filter( 'woocommerce_integrations', [ $this, 'register_integration' ] );
			}

			// add shipping method information to the system status report
			add_action( 'woocommerce_system_status_report', [ $this, 'add_system_status_information' ] );

			// «Доставка» tab (Task 4; issue #362): every shipping plugin needs it, so
			// declare it unconditionally — same synchronous-during-add_hooks() reasoning
			// as the Location Provider declaration immediately below (it must run before
			// Shipping_Settings_Tab's own `init` priority 25 registration hook fires).
			Settings\Shipping_Settings_Tab::instance()->declare_shipping_plugin();

			// #1176: the city limit on WooCommerce's own «Самовывоз». Store-wide and idempotent — the first shipping
			// plugin to get here hooks it, the rest are a no-op; no plugin has to opt in.
			Location\Core_Pickup_City_Limit::instance()->register();

			// Location Provider layer (Task 3): declare need with the shared registry
			// singleton so its activation gate opens and its store setting appears.
			// Declared HERE, synchronously during add_hooks() — which the constructor
			// calls directly, not via another hook — rather than through the lazy
			// accessor pattern used for get_map_provider_registry()/get_checkout_handler()
			// below: this is a one-way DECLARATION into a registry shared across every
			// plugin in the fleet, not a per-plugin instance this class itself owns and
			// builds on demand. It must run before the registry's own `init`-time
			// collection hook fires (Location_Provider_Registry::collect(), hooked at
			// priority 20) — true for every plugin, since plugin construction happens at
			// `plugins_loaded`, always before `init`.
			if ( $this->needs_location_provider() ) {
				Location\Location_Provider_Registry::instance()->declare_needed();

				// kalbac/woocommerce-yandex-delivery#150: on WooCommerce < 11.4 the customer's location record must
				// survive a session save by a request that never read it — see the method for the request that does.
				Session_Key_Merger::protect_location_record();
			}

			// wire the host-supplied subsystems; each accessor returns null in the base,
			// so a plugin that does not supply a subsystem leaves it inert (null-guarded).
			// (Explicit null checks, not the nullsafe `?->` operator: this codebase
			// supports PHP 7.4, where `?->` is a parse error.)

			// checkout field injection + posted-data processing/save
			$checkout_handler = $this->get_checkout_handler();
			if ( null !== $checkout_handler ) {
				// #1036: the memoized default-locality lookup lives on the Location_Service
				// INSTANCE — hand the handler this plugin's one shared façade (an explicitly
				// injected one is kept) so a failing provider is waited on once per render.
				$checkout_handler->adopt_location_service( $this->get_location_service() );
				$checkout_handler->register();

				// SP-11 C-1 (#1087): the Checkout Blocks locality chooser. Fleet-wide and idempotent —
				// the first plugin to get here answers for all of them (Locality_Blocks' own docblock).
				// Wired here, next to the handler's own registration, rather than inside it: the
				// chooser is a Blocks-surface adapter, and the handler's hook list is the classic one.
				\Woodev\Framework\Shipping\Checkout\Blocks\Locality_Blocks::register( $checkout_handler );
			}

			// #1420: developer notice for a plugin that declares only part of the Location Provider layer. Here, not
			// next to declare_needed() above, because the checkout handler's declared fields are known only now.
			$this->report_half_declared_location_layer( $checkout_handler );

			// inbound carrier webhook REST route
			$webhook_handler = $this->get_webhook_handler();
			if ( null !== $webhook_handler ) {
				$webhook_handler->register();
			}

			// #954: the delayed export retry is carried out by WP-Cron / the Action Scheduler runner,
			// with no admin request in sight. The hook is wired here, in EVERY request of a shipping
			// plugin, so an action due while the carrier registers itself only under is_admin() — or not
			// at all, the plugin being deactivated — still reaches the registry, which then says on the
			// order that the carrier was not found instead of letting the action complete in silence.
			// add_action() ignores a second identical callback, so the registry's own wiring is harmless.
			add_action( Order\Export_Retry::HOOK, [ Admin\Orders\Orders_Registry::instance(), 'run_export_retry' ] );

			// #1007: the same reasoning for the background auto-export and the cancellation at the
			// carrier. An order changes status on the storefront (a payment gateway's callback, the
			// thank-you page) and in cron as much as in the admin, and the cancellation runs from the
			// queue — so both hooks are wired in every request, not only where the carrier registered
			// itself for the admin.
			add_action( 'woocommerce_order_status_changed', [ Admin\Orders\Orders_Registry::instance(), 'handle_order_status_changed' ], 20, 4 );
			add_action( Order\Carrier_Cancel::HOOK, [ Admin\Orders\Orders_Registry::instance(), 'run_cancel_at_carrier' ] );

			// admin suite. Shipping_Admin self-wires its admin_init/admin_menu
			// registration in its constructor, so obtaining the host instance is what
			// makes its handlers + pages live; calling register_handlers()/register_pages()
			// here would double-register and fire before admin_menu.
			if ( is_admin() ) {
				$this->get_shipping_admin();
			}

			// NOTE: the REST API handler is already initialized by the base lifecycle
			// (Woodev_Plugin::__construct() -> init_rest_api_handler()), so it is not
			// re-wired here.
		}

		/**
		 * Registers the shared order-item meta filters once for the whole carrier fleet.
		 *
		 * @since 2.0.2
		 */
		private static function register_order_item_meta_filters( array $method_classes ): void {

			foreach ( $method_classes as $method_class ) {
				$method_id = $method_class::get_method_id();
				$keys      = array_merge( Shipping_Method::get_hidden_order_item_meta_keys(), $method_class::get_hidden_order_item_meta_keys() );

				self::$hidden_order_item_meta_keys_by_method[ $method_id ] = array_values(
					array_unique(
						array_merge( self::$hidden_order_item_meta_keys_by_method[ $method_id ] ?? [], $keys )
					)
				);
				self::$hidden_order_item_meta_keys = array_values( array_unique( array_merge( self::$hidden_order_item_meta_keys, $keys ) ) );
			}

			if ( self::$order_item_meta_filters_registered ) {
				return;
			}

			self::$order_item_meta_filters_registered = true;
			add_filter( 'woocommerce_hidden_order_itemmeta', [ self::class, 'hide_order_item_meta_from_admin' ] );
			add_filter( 'woocommerce_order_item_get_formatted_meta_data', [ self::class, 'hide_order_item_meta_from_formatted_display' ], 10, 2 );
		}

		/**
		 * Registers the fleet-wide «keep the buyer's carrier method» filter once (#1266).
		 *
		 * WooCommerce re-picks the DEFAULT method whenever the package's rate set changes at all
		 * (`wc_get_chosen_shipping_method_for_package()`, `wc-cart-functions.php` ~452, via
		 * `wc_shipping_methods_have_changed()` ~591), and the only chosen method it protects is its own local
		 * pickup (`wc_get_default_shipping_method_for_package()` ~503). Carrier plugins on the framework are not
		 * protected, so a rate that appears or vanishes mid-checkout silently swaps a chosen carrier pickup for
		 * «Free shipping». One filter serves every carrier plugin of the process: each plugin only contributes
		 * its method ids to the shared registry.
		 *
		 * @since 2.0.2
		 *
		 * @param string[] $method_classes shipping method class names of the registering plugin
		 */
		private static function register_chosen_method_filter( array $method_classes ): void {

			foreach ( $method_classes as $method_class ) {
				self::$carrier_method_ids[ $method_class::get_method_id() ] = true;
			}

			if ( self::$chosen_method_filter_registered ) {
				return;
			}

			self::$chosen_method_filter_registered = true;
			add_filter( 'woocommerce_shipping_chosen_method', [ self::class, 'keep_chosen_carrier_method' ], 10, 3 );
		}

		/**
		 * Keeps the rate the buyer already chose when it belongs to a framework carrier and is still offered.
		 *
		 * Both the classic checkout and the Store API cart go through `wc_get_chosen_shipping_method_for_package()`
		 * (the block cart's `CartController` calls the same function), so one filter covers both. Anything else —
		 * nothing chosen yet, the chosen rate gone from the package, or a rate that is not a framework carrier's —
		 * returns WooCommerce's own default untouched, so a coupon's free-shipping default is never overridden for
		 * a foreign method.
		 *
		 * @since 2.0.2
		 *
		 * @internal Hooked on `woocommerce_shipping_chosen_method`; not for direct calls.
		 *
		 * @param mixed $default       the default rate id WooCommerce settled on
		 * @param mixed $rates         the package's rates, keyed by rate id
		 * @param mixed $chosen_method the rate id previously chosen (false when none)
		 * @return mixed
		 */
		public static function keep_chosen_carrier_method( $default, $rates = [], $chosen_method = '' ) {

			if ( ! is_string( $chosen_method ) || '' === $chosen_method || ! is_array( $rates ) || ! array_key_exists( $chosen_method, $rates ) ) {
				return $default;
			}

			$method_id = explode( ':', $chosen_method )[0];

			return isset( self::$carrier_method_ids[ $method_id ] ) ? $chosen_method : $default;
		}

		/**
		 * Whether a rate belongs to a method some framework carrier declared.
		 *
		 * @internal
		 *
		 * @since 2.1.38
		 *
		 * @param string $rate_id a rate id, `method_id` or `method_id:instance_id`.
		 * @return bool
		 */
		public static function is_carrier_rate( string $rate_id ): bool {
			return isset( self::$carrier_method_ids[ explode( ':', $rate_id )[0] ] );
		}

		/**
		 * Adds framework and carrier-declared order-item keys to WooCommerce's admin hidden list.
		 *
		 * WooCommerce's admin item-meta view applies this filter to keys with and without a leading underscore.
		 *
		 * @since 2.0.2
		 *
		 * @param string[]|mixed $hidden_meta_keys Meta keys hidden by WooCommerce and other extensions (another filter may break the type).
		 * @return string[]
		 */
		public static function hide_order_item_meta_from_admin( $hidden_meta_keys ): array {
			return array_values( array_unique( array_merge( (array) $hidden_meta_keys, self::$hidden_order_item_meta_keys ) ) );
		}

		/**
		 * Removes carrier-declared keys from WooCommerce's formatted order-item meta output.
		 *
		 * WooCommerce's normal formatter hides underscore-prefixed keys by default; this filter also hides any
		 * carrier-declared keys that do not use that convention when the formatted meta is rendered.
		 *
		 * @since 2.0.2
		 *
		 * @param array|mixed $formatted_meta Formatted metadata, indexed by metadata id (another filter may break the type).
		 * @param mixed       $item Order item being formatted.
		 * @return array|mixed
		 */
		public static function hide_order_item_meta_from_formatted_display( $formatted_meta, $item ) {

			if ( ! is_array( $formatted_meta ) || ! is_object( $item ) || ! method_exists( $item, 'get_method_id' ) ) {
				return $formatted_meta;
			}

			$hidden_meta_keys = self::$hidden_order_item_meta_keys_by_method[ $item->get_method_id() ] ?? [];

			foreach ( $formatted_meta as $meta_id => $meta ) {
				if ( isset( $meta->key ) && in_array( $meta->key, $hidden_meta_keys, true ) ) {
					unset( $formatted_meta[ $meta_id ] );
				}
			}

			return $formatted_meta;
		}

		/**
		 * Registers shipping methods with WooCommerce.
		 *
		 * @since 1.5.0
		 * @since 2.0.2 #842: the class-list resolution (filter, non-array fallback,
		 *              validation) moved into {@see self::get_valid_shipping_method_classes()},
		 *              shared with {@see self::get_declared_shipping_method_ids()}; this
		 *              method's own behaviour — same filter, same fallback, same
		 *              validation, same actions, same order — is unchanged.
		 *
		 * @param array $methods existing methods
		 * @return array
		 */
		final public function register_shipping_methods( array $methods ): array {

			foreach ( $this->get_valid_shipping_method_classes() as $class ) {

				$method_id = $class::get_method_id();

				/**
				 * Fires before a shipping method is registered.
				 *
				 * @since 1.5.0
				 *
				 * @param string $method_id method ID
				 * @param string $class method class name
				 * @param Shipping_Plugin $plugin plugin instance
				 */
				do_action( 'woodev_shipping_plugin_before_register_method', $method_id, $class, $this );

				$methods[ $method_id ] = $class;

				$this->add_shipping_method( $method_id, $class );

				/**
				 * Fires after a shipping method is registered.
				 *
				 * @since 1.5.0
				 *
				 * @param string $method_id method ID
				 * @param string $class method class name
				 * @param Shipping_Plugin $plugin plugin instance
				 */
				do_action( 'woodev_shipping_plugin_after_register_method', $method_id, $class, $this );
			}

			/**
			 * Filters the final registered methods array.
			 *
			 * A return that is not an array is discarded and the methods
			 * registered so far are returned instead — this method's `array`
			 * return type makes any other return a fatal `TypeError` on every
			 * cart/checkout shipping calculation.
			 *
			 * @since 1.5.0
			 * @since 2.0.2 A non-array return is discarded; the pre-filter methods
			 *              are returned instead of trusting the return's type.
			 *
			 * @param array $methods registered methods
			 * @param Shipping_Plugin $plugin plugin instance
			 */
			$filtered_methods = apply_filters( 'woodev_shipping_plugin_registered_methods', $methods, $this );

			return is_array( $filtered_methods ) ? $filtered_methods : $methods;
		}

		/**
		 * Resolves this plugin's own valid shipping method classes: the
		 * `woodev_shipping_plugin_method_classes`-filtered class list (falling back
		 * to the unfiltered {@see self::get_shipping_method_classes()} for a
		 * non-array return), restricted to {@see self::is_valid_shipping_method_class()}.
		 *
		 * Shared by {@see self::register_shipping_methods()} and
		 * {@see self::get_declared_shipping_method_ids()} so the two can never drift.
		 *
		 * @since 2.0.2 #842
		 *
		 * @return class-string<Shipping_Method>[]
		 */
		private function get_valid_shipping_method_classes(): array {

			/**
			 * Filters the shipping method classes before registration.
			 *
			 * A return that is not an array is discarded and the plugin's own
			 * class list is used instead. A non-array value here does not fatal —
			 * `foreach` on it is a silent no-op — but it makes every shipping
			 * method vanish from checkout with nothing in the logs, which is worse.
			 *
			 * @since 1.5.0
			 * @since 2.0.2 A non-array return is discarded; the plugin's own class
			 *              list is used instead of trusting the return's type.
			 *
			 * @param array $method_classes shipping method class names
			 * @param Shipping_Plugin $plugin plugin instance
			 */
			$filtered_classes = apply_filters( 'woodev_shipping_plugin_method_classes', $this->get_shipping_method_classes(), $this );

			$classes = is_array( $filtered_classes ) ? $filtered_classes : $this->get_shipping_method_classes();

			return array_values( array_filter( $classes, [ $this, 'is_valid_shipping_method_class' ] ) );
		}

		/**
		 * Returns the shipping method ids this plugin DECLARES, derived statically
		 * via `Shipping_Method::get_method_id()` — no shipping method is constructed.
		 *
		 * This is the side-effect-free counterpart to {@see self::get_shipping_method_ids()},
		 * which only reflects `add_shipping_method()` calls made from
		 * {@see self::register_shipping_methods()}, and which WooCommerce runs on its
		 * own schedule (see that method's docblock) — reaching it early means
		 * constructing every shipping method now. This method never does that;
		 * it is the authoritative source for
		 * {@see \Woodev\Framework\Shipping\Admin\Orders\Orders_Registry::check_method_ids_contract()}
		 * (card #842).
		 *
		 * Applies the `woodev_shipping_plugin_method_classes` filter a SECOND time
		 * (once here, once whenever `register_shipping_methods()` itself runs) —
		 * acceptable because the filter is a pure list transform with no side
		 * effects of its own.
		 *
		 * @since 2.0.2 #842
		 *
		 * @return string[] shipping method id strings
		 */
		public function get_declared_shipping_method_ids(): array {

			$ids = [];

			foreach ( $this->get_valid_shipping_method_classes() as $class ) {
				$ids[] = $class::get_method_id();
			}

			return $ids;
		}

		/**
		 * Renders this plugin's extra information under a shipping rate on the order form.
		 *
		 * This is the CLASSIC order form's only seam for it. WooCommerce's own
		 * `cart/cart-shipping.php` prints the rate label and nothing else, then fires
		 * `woocommerce_after_shipping_rate` — so a method description, a delivery
		 * estimate or a pickup-point button all have to be echoed from here. The block
		 * order form takes a different route entirely: it reads `description` and
		 * `delivery_time` off the `WC_Shipping_Rate` through the Store API, which
		 * {@see Shipping_Method::apply_rate_attributes()} fills in.
		 *
		 * The base renders the rate's delivery time here too (#1558), because WooCommerce prints it in the
		 * block order form only. A plugin that adds its own estimate under the `delivery_time` key replaces
		 * ours; under another key, ours is dropped when that block already shows the same time
		 * ({@see self::without_repeated_delivery_time()}), so an older plugin does not print it twice.
		 *
		 * The base renders the merchant's Description here, because that field is a
		 * REQUIRED part of every woodev shipping plugin — settings screen AND order
		 * form, on both form types. Until 2.0.2 the framework only DECLARED the field
		 * and each plugin echoed it itself: `woocommerce-edostavka`,
		 * `woocommerce-yandex-delivery` and `woodev-russian-post` each carry a
		 * near-identical `woocommerce_after_shipping_rate` handler for it. That
		 * duplication is the mechanism this method absorbs.
		 *
		 * Anything carrier-specific stays with the plugin, through the filter below:
		 * a delivery estimate read off the rate meta, a commission line, a
		 * pickup-point button. The filter receives an array keyed by block name, so a
		 * plugin can add, replace or drop a block rather than append blindly.
		 *
		 * Printed only under the rate the customer has chosen ({@see self::is_rate_selected()}) and
		 * styled as a card by `additional-info.css` ({@see self::enqueue_additional_info_styles()}).
		 *
		 * @since 2.0.2
		 *
		 * @internal Hooked on `woocommerce_after_shipping_rate`; not for direct calls.
		 *
		 * @param \WC_Shipping_Rate $rate  the rate being rendered
		 * @param int               $index the package index
		 */
		public function render_rate_additional_info( $rate, $index = 0 ): void {

			if ( ! $rate instanceof \WC_Shipping_Rate ) {
				return;
			}

			// Only our own methods. Checked against the registry this plugin filled at
			// `woocommerce_shipping_methods` time — reading `$this->methods` directly
			// rather than through get_shipping_method_ids(), whose assert() would fire
			// for a plugin that registered none.
			if ( ! array_key_exists( $rate->get_method_id(), $this->methods ) ) {
				return;
			}

			$method = \WC_Shipping_Zones::get_shipping_method( $rate->get_instance_id() );

			if ( ! $method instanceof Shipping_Method ) {
				return;
			}

			// Only under the rate the customer has chosen — the other rates' cards would
			// stack up to a wall of text. WooCommerce re-renders this block on every
			// rate change (`updated_checkout`, the cart's shipping AJAX), after saving
			// the new choice to the session, so no script is needed to follow it.
			if ( ! self::is_rate_selected( (string) $rate->get_id(), (int) $index, self::read_chosen_shipping_methods(), self::count_rates_in_package( (int) $index ) ) ) {
				return;
			}

			$blocks      = [];
			$description = trim( (string) $method->get_option( 'description', '' ) );

			if ( '' !== $description ) {
				$blocks['description'] = sprintf(
					'<p class="woodev-shipping-method-description %s-method-description">%s</p>',
					esc_attr( $this->get_id_dasherized() ),
					wp_kses_post( $description )
				);
			}

			$delivery_time_block = $this->get_delivery_time_block( $rate );

			if ( '' !== $delivery_time_block ) {
				$blocks['delivery_time'] = $delivery_time_block;
			}

			/**
			 * Filters the blocks rendered under a shipping rate on the order form.
			 *
			 * This is where a plugin adds what only it knows: a delivery estimate from
			 * the rate meta, a commission line, a pickup-point button. Keys name the
			 * block so a plugin can replace or remove one instead of only appending.
			 *
			 * ⚠ Values are echoed as HTML. Escape your own block — the framework
			 * escapes only the blocks it builds itself, because a plugin legitimately
			 * needs markup `wp_kses_post()` would strip (a `<button>`, a hidden input).
			 *
			 * A return that is not an array is discarded and the pre-filter blocks are
			 * rendered instead.
			 *
			 * @since 2.0.2
			 *
			 * @param array             $blocks block name => HTML
			 * @param \WC_Shipping_Rate $rate   the rate being rendered
			 * @param Shipping_Method   $method the method that produced it
			 * @param int               $index  the package index
			 * @param Shipping_Plugin   $plugin plugin instance
			 */
			$filtered = apply_filters( 'woodev_shipping_rate_additional_info', $blocks, $rate, $method, $index, $this );

			if ( is_array( $filtered ) ) {
				$blocks = $filtered;
			}

			$blocks = $this->without_repeated_delivery_time( $blocks, $delivery_time_block );

			$blocks = array_filter(
				$blocks,
				static function ( $block ) {
					return is_string( $block ) && '' !== trim( $block );
				}
			);

			if ( empty( $blocks ) ) {
				return;
			}

			printf(
				'<div class="woodev-shipping-method-additional-info %s-method-additional-info">%s</div>',
				esc_attr( $this->get_id_dasherized() ),
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each block is escaped by whoever built it; see the filter docblock.
				implode( '', $blocks )
			);
		}

		/**
		 * Builds the delivery-time block of a rate for the classic order form (#1558).
		 *
		 * WooCommerce prints the rate's `delivery_time` only in the block order form, so the classic form
		 * needs it printed here, for every carrier. The carrier's own wording is shown as it is, without a
		 * label of ours ("2-4 days"). The block order form never reaches this method, so the time is not
		 * shown twice. `WC_Shipping_Rate::get_delivery_time()` exists since WooCommerce 9.2; on an older
		 * one there is nothing to print.
		 *
		 * @since 2.0.23
		 *
		 * @param \WC_Shipping_Rate $rate The rate being rendered.
		 * @return string The escaped HTML, or an empty string when the rate has no delivery time.
		 */
		private function get_delivery_time_block( \WC_Shipping_Rate $rate ): string {
			if ( ! is_callable( [ $rate, 'get_delivery_time' ] ) ) {
				return '';
			}

			$delivery_time = trim( (string) $rate->get_delivery_time() );

			if ( '' === $delivery_time ) {
				return '';
			}

			return sprintf(
				'<p class="woodev-shipping-method-delivery-time %s-method-delivery-time">%s</p>',
				esc_attr( $this->get_id_dasherized() ),
				esc_html( $delivery_time )
			);
		}

		/**
		 * Drops the framework's own delivery-time block when another block already shows the same time (#1558).
		 *
		 * A carrier plugin written before the framework printed the time itself adds its own estimate to the
		 * `woodev_shipping_rate_additional_info` blocks (Yandex does, under `yandex_interval`). The highest
		 * framework version on a site serves every plugin, so such a plugin meets this block before it has
		 * been updated; the check lives here, not in the plugin. Blocks are compared by their visible text
		 * (tags stripped, whitespace collapsed). A `delivery_time` block a plugin replaced is never touched.
		 *
		 * @since 2.0.23
		 *
		 * @param array<string, mixed> $blocks     The blocks after the filter, block name => HTML.
		 * @param string               $own_block  The block {@see self::get_delivery_time_block()} built, or ''.
		 * @return array<string, mixed>
		 */
		private function without_repeated_delivery_time( array $blocks, string $own_block ): array {
			if ( '' === $own_block || ( $blocks['delivery_time'] ?? null ) !== $own_block ) {
				return $blocks;
			}

			$needle = self::get_visible_text( $own_block );

			foreach ( $blocks as $name => $block ) {
				if ( 'delivery_time' === $name || ! is_string( $block ) ) {
					continue;
				}

				if ( false !== strpos( self::get_visible_text( $block ), $needle ) ) {
					unset( $blocks['delivery_time'] );

					break;
				}
			}

			return $blocks;
		}

		/**
		 * The text a visitor reads in a block of HTML: tags stripped, entities decoded, whitespace collapsed.
		 *
		 * @since 2.0.23
		 *
		 * @param string $html The block.
		 * @return string
		 */
		private static function get_visible_text( string $html ): string {
			$text = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' );

			return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		}

		/**
		 * Whether the additional-info card belongs under this rate — i.e. the customer has it chosen.
		 *
		 * Pure, so the rule is testable without WooCommerce. It mirrors what WooCommerce's own
		 * `cart/cart-shipping.php` does to tick a radio, with two deliberate openings:
		 *
		 * - a LONE rate is always shown — the template prints it as a hidden input, never a radio,
		 *   so there is nothing to "choose" and the customer could not otherwise ever see it;
		 * - an UNKNOWN state (no session, or a package whose rates could not be counted) shows the
		 *   card — losing information the customer needs is worse than showing one card too many.
		 *
		 * With several rates and nothing chosen yet the template ticks no radio, and so no card is shown.
		 *
		 * @since 2.0.2
		 *
		 * @param string                       $rate_id          the rate being rendered, e.g. `edostavka_courier:7`
		 * @param int                          $index            the package index
		 * @param array<int|string,mixed>|null $chosen      the session's `chosen_shipping_methods`, `null` when there is no session
		 * @param int                          $rates_in_package how many rates the package offers; `0` when unknown
		 *
		 * @return bool
		 */
		public static function is_rate_selected( string $rate_id, int $index, ?array $chosen, int $rates_in_package ): bool {

			if ( null === $chosen || $rates_in_package <= 1 ) {
				return true;
			}

			return isset( $chosen[ $index ] ) && (string) $chosen[ $index ] === $rate_id;
		}

		/**
		 * The session's `chosen_shipping_methods`, or `null` when there is no session to read.
		 *
		 * Read the way `wc_cart_totals_shipping_html()` reads it (`WC()->session`, guarded with `??`
		 * rather than the codebase's usual `function_exists( 'WC' )` — see Checkout_Field_Policy for why).
		 *
		 * @since 2.0.2
		 *
		 * @return array<int|string,mixed>|null
		 */
		private static function read_chosen_shipping_methods(): ?array {

			if ( ! function_exists( 'WC' ) ) {
				return null;
			}

			$session = WC()->session ?? null;

			if ( ! $session ) {
				return null;
			}

			return (array) $session->get( 'chosen_shipping_methods' );
		}

		/**
		 * How many rates the given shipping package offers; `0` when it cannot be told.
		 *
		 * @since 2.0.2
		 *
		 * @param int $index the package index
		 *
		 * @return int
		 */
		private static function count_rates_in_package( int $index ): int {

			if ( ! function_exists( 'WC' ) || ! WC()->shipping() ) {
				return 0;
			}

			$packages = WC()->shipping()->get_packages();

			return isset( $packages[ $index ]['rates'] ) && is_array( $packages[ $index ]['rates'] ) ? count( $packages[ $index ]['rates'] ) : 0;
		}

		/**
		 * Enqueues the additional-info card stylesheet on the pages that print the block.
		 *
		 * The block is printed by the CLASSIC order form and cart (`woocommerce_after_shipping_rate`
		 * does not fire for the block form), so the sheet is only loaded on those two pages. The
		 * version is the file's own mtime, so an edited stylesheet is never served stale.
		 *
		 * @internal Hooked on `wp_enqueue_scripts`; not for direct calls.
		 *
		 * @since 2.0.2
		 */
		public function enqueue_additional_info_styles(): void {

			if ( ! function_exists( 'is_checkout' ) || ! ( is_checkout() || is_cart() ) ) {
				return;
			}

			$path = __DIR__ . '/assets/css/frontend/additional-info' . self::get_assets_suffix() . '.css';

			if ( ! file_exists( $path ) ) {
				return;
			}

			wp_enqueue_style( 'woodev-shipping-additional-info', plugins_url( basename( $path ), $path ), [], (string) filemtime( $path ) );
		}

		/**
		 * Validates a shipping method class.
		 *
		 * @since 1.5.0
		 *
		 * @param string $class class name
		 * @return bool
		 */
		protected function is_valid_shipping_method_class( string $class ): bool {
			return is_subclass_of( $class, Shipping_Method::class );
		}

		/**
		 * Registers the integration class with WooCommerce.
		 *
		 * @since 1.5.0
		 *
		 * @param array $integrations existing integrations
		 * @return array
		 */
		public function register_integration( array $integrations ): array {
			return array_merge( $integrations, [ get_class( $this->get_integration_handler() ) ] );
		}

		/**
		 * «Не показывать на странице корзины» (`disable_methods_on_cart` of {@see Settings\Advanced_Settings}), step 1:
		 * while the cart page is shown, marks the cart's shipping packages with this plugin's id.
		 *
		 * The mark is what keeps WooCommerce's shipping cache honest. `WC_Shipping::calculate_shipping_for_package()`
		 * runs `woocommerce_package_rates` only when it RECALCULATES — it stores the already-filtered rates in the
		 * session under the package's hash and, on a hash hit, returns the stored rates without running the filter
		 * (WooCommerce's own «shipping debug mode» is the one thing that bypasses it). A filter that hid the carrier
		 * on the cart page alone would therefore poison the cache both ways: the cart's filtered rates would be
		 * served at checkout, and checkout's full rates would be served on the cart. The mark is part of the
		 * package, so it is part of the hash: the cart page and checkout never share a cache entry, and each
		 * recalculates (and calls the carrier API) once when the shopper moves between them.
		 *
		 * Only a plugin whose option is ON marks anything, so a shop that never turns it on keeps its hashes — and
		 * its cache hits — exactly as they were. The decision rests on that option and the request context ALONE,
		 * never on the registered-method map: on a cold request WooCommerce collects the cart's packages BEFORE
		 * `woocommerce_shipping_methods` registers the methods (and a cache hit never loads them at all), so a map
		 * check would leave both pages sharing one unmarked hash. The same detection serves the classic cart (`is_cart()`) and the
		 * block cart's Store API requests ({@see self::is_cart_page_request()}).
		 *
		 * @since 2.0.2
		 *
		 * @internal Hooked on `woocommerce_cart_shipping_packages`; not for direct calls.
		 *
		 * @param mixed $packages the cart's shipping packages.
		 * @return mixed the packages, each with this plugin's id in `woodev_hidden_on_cart` while on the cart page.
		 */
		public function mark_cart_page_packages( $packages ) {

			if ( ! is_array( $packages ) || [] === $packages || ! $this->is_cart_page_request() || ! $this->get_advanced_settings()->is_hidden_on_cart() ) {
				return $packages;
			}

			foreach ( $packages as $key => $package ) {
				if ( is_array( $package ) ) {
					$marked   = isset( $package[ self::CART_PAGE_PACKAGE_KEY ] ) && is_array( $package[ self::CART_PAGE_PACKAGE_KEY ] ) ? $package[ self::CART_PAGE_PACKAGE_KEY ] : [];
					$marked[] = $this->get_id();

					$packages[ $key ][ self::CART_PAGE_PACKAGE_KEY ] = array_values( array_unique( $marked ) );
				}
			}

			return $packages;
		}

		/**
		 * «Не показывать на странице корзины», step 2: removes this carrier's rates from a package that
		 * {@see self::mark_cart_page_packages()} marked for this plugin. At checkout the package carries no mark, so
		 * the carrier is offered as usual.
		 *
		 * Decided by the MARK on the package, not by re-detecting the page: the filter runs only on a recalculation
		 * (see step 1), and the mark is what tells a cart-page package from a checkout one and gives each its own
		 * cache entry. Skipping the carrier in `calculate_shipping()` instead would be wrong for the same reason.
		 *
		 * The v1 plugin showed its option (and honoured it) only while WooCommerce's shipping calculator on the cart
		 * was off. That condition is dropped: the option is an explicit choice, whatever the calculator does.
		 *
		 * @since 2.0.2
		 *
		 * @internal Hooked on `woocommerce_package_rates`; not for direct calls.
		 *
		 * @param mixed $rates   the package's rates, keyed by rate id.
		 * @param mixed $package the package the rates were calculated for.
		 * @return mixed the rates without this carrier's own for a package marked for the cart page.
		 */
		public function hide_rates_on_cart_page( $rates, $package = [] ) {

			if ( ! is_array( $rates ) || [] === $this->methods || ! is_array( $package ) || ! isset( $package[ self::CART_PAGE_PACKAGE_KEY ] ) || ! in_array( $this->get_id(), (array) $package[ self::CART_PAGE_PACKAGE_KEY ], true ) ) {
				return $rates;
			}

			foreach ( $rates as $rate_id => $rate ) {
				if ( $rate instanceof \WC_Shipping_Rate && array_key_exists( $rate->get_method_id(), $this->methods ) ) {
					unset( $rates[ $rate_id ] );
				}
			}

			return $rates;
		}

		/**
		 * Whether the rates are being calculated for the CART page: the classic cart (`is_cart()`), or a Store API
		 * request made from the cart page — the block cart prices shipping over the Store API, where `is_cart()` is
		 * false and the only trace of the page is the request's referer.
		 *
		 * @return bool
		 */
		private function is_cart_page_request(): bool {

			if ( ! function_exists( 'is_cart' ) ) {
				return false;
			}

			if ( is_cart() ) {
				return true;
			}

			$woocommerce = function_exists( 'WC' ) ? WC() : null;

			// `is_store_api_request()` exists from WooCommerce 9.0; the block cart's shipping adapter needs 9.9.
			if ( ! function_exists( 'wc_get_cart_url' ) || ! is_object( $woocommerce ) || ! method_exists( $woocommerce, 'is_store_api_request' ) || ! $woocommerce->is_store_api_request() ) {
				return false;
			}

			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$referer = isset( $_SERVER['HTTP_REFERER'] ) && is_string( $_SERVER['HTTP_REFERER'] ) ? wp_unslash( $_SERVER['HTTP_REFERER'] ) : '';
			$from    = '' !== $referer ? wp_parse_url( $referer, PHP_URL_PATH ) : null;
			$cart    = wp_parse_url( wc_get_cart_url(), PHP_URL_PATH );

			return is_string( $from ) && is_string( $cart ) && untrailingslashit( $from ) === untrailingslashit( $cart );
		}

		/**
		 * Gets the integration handler instance.
		 *
		 * @since 1.5.0
		 *
		 * @return Settings\Shipping_Integration|null
		 */
		public function get_integration_handler(): ?Settings\Shipping_Integration {
			return null;
		}

		/**
		 * Gets a setting value from the integration handler.
		 *
		 * @since 1.5.0
		 *
		 * @param string $key setting key
		 * @param mixed  $default default value
		 * @return mixed
		 */
		public function get_integration_option( string $key, $default = null ) {

			$handler = $this->get_integration_handler();

			if ( $handler ) {
				return $handler->get_option( $key, $default );
			}

			// fallback to option directly
			$settings = get_option( 'woocommerce_' . $this->get_id_underscored() . '_settings', [] );

			return $settings[ $key ] ?? $default;
		}

		/**
		 * Declares carrier presets in centimetres and kilograms. Override to supply stable ids and cost modes.
		 *
		 * @since 2.0.2
		 * @return array<int,array>
		 */
		public function get_box_presets(): array {
			return [];
		}

		/**
		 * Declares packing defaults even when a carrier has no preset boxes.
		 *
		 * @since 2.0.2
		 * @return bool
		 */
		public function uses_boxes(): bool {
			return [] !== $this->get_box_presets();
		}

		/**
		 * This carrier's packing defaults and preset choices.
		 *
		 * @since 2.0.2
		 * @return Settings\Packaging_Settings
		 */
		public function get_packaging_settings(): Settings\Packaging_Settings {
			if ( null === $this->packaging_settings ) {
				$this->packaging_settings = new Settings\Packaging_Settings( $this->get_id_underscored(), $this->get_box_presets() );
			}
			return $this->packaging_settings;
		}

		/**
		 * Loads the script behind a Woodev method's instance form: `show_if` visibility
		 * ({@see Instance_Field_Conditions}) and the enhanced-select fix for the zone modal.
		 *
		 * Enqueued on the shipping settings screen only — the one place a method's form renders, both as
		 * the method's own page and as the modal WooCommerce opens from the zone screen.
		 *
		 * @since 2.0.2
		 * @return void
		 */
		public function enqueue_instance_form_script(): void {
			if ( ! isset( $_GET['page'], $_GET['tab'] ) || 'wc-settings' !== $_GET['page'] || 'shipping' !== $_GET['tab'] ) {
				return;
			}
			// The cities list of the city limit (#1176) — its own handle, so it is not held back by the guard below.
			Location\City_Limit_Form::enqueue( $this );
			// Several carrier plugins share this handle: the first one enqueues it and adds the inline script, the rest stop here.
			if ( wp_script_is( 'woodev-instance-field-conditions', 'enqueued' ) ) {
				return;
			}
			$path = __DIR__ . '/assets/js/admin/instance-field-conditions' . self::get_assets_suffix() . '.js';
			wp_enqueue_script( 'woodev-instance-field-conditions', plugins_url( basename( $path ), $path ), [ 'jquery' ], (string) filemtime( $path ), true );
			// WooCommerce initialises .wc-product-search / .wc-enhanced-select on page load and on this event only; a method's
			// settings open later in a WCBackboneModal whose wc_backbone_modal_loaded handler never fires it, so the selects stay plain.
			wp_add_inline_script(
				'woodev-instance-field-conditions',
				"jQuery( document.body ).on( 'wc_backbone_modal_loaded', function () { jQuery( document.body ).trigger( 'wc-enhanced-select-init' ); } );"
			);
		}

		/**
		 * The «Выгрузка заказов» settings of this carrier (#1007): auto-export on / off, the statuses it fires
		 * on, and the status a delivered order gets. Stored per plugin, edited on the plugin's own tab of the
		 * framework settings page (`woodev-settings`), and read by {@see Order\Order_Automation} and
		 * {@see Order\Delivered_Order_Status}.
		 *
		 * The first call carries the v1 values over from the WooCommerce integration option, once
		 * ({@see Settings\Export_Settings::migrate_from_integration()}).
		 *
		 * @since 2.0.2
		 *
		 * @return Settings\Export_Settings
		 */
		public function get_export_settings(): Settings\Export_Settings {

			if ( null === $this->export_settings ) {
				// the v1 option's name comes from the integration handler itself, when there is one
				$this->export_settings = new Settings\Export_Settings(
					$this->get_id_underscored(),
					function (): ?string {
						$handler = $this->get_integration_handler();

						return $handler ? $handler->get_option_key() : null;
					}
				);
			}

			return $this->export_settings;
		}

		/**
		 * The «Дополнительно» settings of this carrier: logging (`enable_debug`) and «Не показывать на странице
		 * корзины» (`disable_methods_on_cart`). Stored per plugin as `woodev_{plugin id}_advanced_{key}`, edited
		 * on the plugin's own tab of the framework settings page.
		 *
		 * The first call carries the v1 values over from the WooCommerce integration option, once
		 * ({@see Settings\Advanced_Settings::migrate_from_integration()}).
		 *
		 * @since 2.0.2
		 *
		 * @return Settings\Advanced_Settings
		 */
		public function get_advanced_settings(): Settings\Advanced_Settings {

			if ( null === $this->advanced_settings ) {
				$this->advanced_settings = new Settings\Advanced_Settings(
					$this->get_id_underscored(),
					function (): ?string {
						$handler = $this->get_integration_handler();

						return $handler ? $handler->get_option_key() : null;
					}
				);
			}

			return $this->advanced_settings;
		}

		/**
		 * This carrier's ONE tab on the framework settings page (`woodev-settings`), id = the plugin id.
		 *
		 * The tab is a {@see \Woodev\Framework\Settings\Composite_Settings_Handler} — the way the
		 * «Доставка» tab composes several handlers — over the carrier's own contribution
		 * ({@see self::get_tab_settings_providers()}) plus the framework's «Выгрузка заказов» section (#1007),
		 * which is added only when the carrier exports orders
		 * ({@see Admin\Orders\Orders_Registry::plugin_exports_orders()}), and the «Дополнительно» section
		 * (logging, hide on cart), which every carrier has — so every carrier has a tab.
		 *
		 * A carrier does NOT override this method: a second provider under the plugin id would be a
		 * duplicate tab, and `Settings_Page_Registry::build_tabs()` keeps only the first. It overrides
		 * {@see self::get_tab_settings_providers()} instead.
		 *
		 * This runs on the read path of every wp-admin page (the settings page collects its tabs on
		 * `admin_menu`), so a carrier's mistake must not fatal it: a contribution whose setting ids collide
		 * with «Выгрузка заказов» or with an earlier contribution — or whose section ids do (a connection id is the
		 * key of the connection-owner map) — is reported with `_doing_it_wrong()` and left out of the tab,
		 * and the framework's «Выгрузка заказов» stays.
		 *
		 * @since 2.0.2
		 * @since 2.0.2 One composite tab per carrier, with an extension point for the carrier's own
		 *              sections (#1014); «Выгрузка заказов» only for a carrier that exports.
		 *
		 * @return \Woodev\Framework\Settings\Settings_Provider[]
		 */
		public function get_settings_providers(): array {

			$providers = parent::get_settings_providers();
			$tab_label = $this->get_plugin_name();
			$has_carrier_label = false;
			$export    = Admin\Orders\Orders_Registry::instance()->plugin_exports_orders( $this ) ? $this->get_export_settings() : null;
			$packaging = $this->uses_boxes() ? $this->get_packaging_settings() : null;
			$advanced  = $this->get_advanced_settings();
			$handlers    = [];
			$sections    = [];
			$args        = [];
			$connections = [];
			// every accepted SECTION id (not only connection ones): «Упаковка», «Выгрузка заказов» and «Дополнительно» are
			// added after the carrier's own but always survive, so their ids are taken from the start
			$section_ids = [ Settings\Advanced_Settings::SECTION_ID => true ];

			if ( null !== $packaging ) {
				$section_ids['packaging'] = true;
			}

			if ( null !== $export ) {
				$section_ids[ Settings\Export_Settings::SECTION_ID ] = true;
			}

			foreach ( $this->get_tab_settings_providers() as $index => $contribution ) {

				if ( ! $contribution instanceof \Woodev\Framework\Settings\Settings_Provider ) {
					_doing_it_wrong(
						__METHOD__,
						sprintf(
							'Carrier "%s": get_tab_settings_providers() must return Settings_Provider instances; entry %s was ignored.',
							esc_html( $this->get_id() ),
							esc_html( (string) $index )
						),
						'2.0.2'
					);
					continue;
				}

				// a descriptor built with a null / foreign handler would fatal the composite (an \Error, not caught below)
				if ( ! $contribution->get_handler() instanceof \Woodev_Abstract_Settings ) {
					_doing_it_wrong(
						__METHOD__,
						sprintf(
							'Carrier "%1$s": the handler of get_tab_settings_providers() entry %2$s is not a Woodev_Abstract_Settings; the entry was ignored.',
							esc_html( $this->get_id() ),
							esc_html( (string) $index )
						),
						'2.0.2'
					);
					continue;
				}

				// The framework's own handlers are validated first, so it is the carrier's contribution that gives way to a clash.
				// A throwaway composite per contribution is O(n^2) in handlers — fine at one to three contributions.
				try {
					new \Woodev\Framework\Settings\Composite_Settings_Handler(
						$this->get_id(),
						array_merge( $handlers, null === $packaging ? [] : [ $packaging ], null === $export ? [] : [ $export ], [ $advanced, $contribution->get_handler() ] )
					);
				} catch ( \InvalidArgumentException $e ) {
					_doing_it_wrong(
						__METHOD__,
						sprintf(
							'Carrier "%1$s": the settings of get_tab_settings_providers() entry %2$s were left out of the tab. %3$s',
							esc_html( $this->get_id() ),
							esc_html( (string) $index ),
							esc_html( $e->getMessage() )
						),
						'2.0.2'
					);
					continue;
				}

				// a section id taken by a framework section or an earlier contribution would silently replace the connection
				// owner (or render two sections under one id) — same policy as the setting-id clash: left out whole
				// null is the "no clash" sentinel: '' is a valid section id, so it cannot be one
				$colliding = null;
				foreach ( $contribution->get_sections() as $section ) {
					if ( isset( $section_ids[ $section->get_id() ] ) ) {
						$colliding = $section->get_id();
						break;
					}
				}

				if ( null !== $colliding ) {
					_doing_it_wrong(
						__METHOD__,
						sprintf(
							'Carrier "%1$s": the sections of get_tab_settings_providers() entry %2$s were left out of the tab: section id "%3$s" is already taken.',
							esc_html( $this->get_id() ),
							esc_html( (string) $index ),
							esc_html( $colliding )
						),
						'2.0.2'
					);
					continue;
				}

				$handlers[] = $contribution->get_handler();
				if ( ! $has_carrier_label && '' !== trim( $contribution->get_label() ) ) {
					$tab_label = $contribution->get_label();
					$has_carrier_label = true;
				}
				$sections   = array_merge( $sections, $contribution->get_sections() );

				// a connection block is tested by the handler that CONTRIBUTED it — not derived from its setting ids,
				// which a handshake block (`create_connection()` with `[]`) does not have (#1028)
				foreach ( $contribution->get_sections() as $section ) {
					$section_ids[ $section->get_id() ] = true;

					if ( $section->is_connection() ) {
						$connections[ $section->get_id() ] = $contribution->get_handler();
					}

					// a check cell of a group table is tested by the same handler (Settings_Table::check())
					foreach ( $section->get_table_check_ids() as $check_id ) {
						$connections[ $check_id ] = $contribution->get_handler();
					}
				}

				// the tab-level attributes: the first contribution that declares one supplies it
				$declared = [
					'capability'        => $contribution->get_declared_capability(),
					'legacy_option_key' => $contribution->get_legacy_option_key(),
					'legacy_page'       => $contribution->get_legacy_page(),
				];

				foreach ( $declared as $key => $value ) {
					if ( null !== $value && ! isset( $args[ $key ] ) ) {
						$args[ $key ] = $value;
					}
				}
			}

			// «Упаковка» follows the carrier's own sections, only for a carrier that packs into boxes
			if ( null !== $packaging ) {
				$handlers[] = $packaging;
				$sections[] = \Woodev\Framework\Settings\Settings_Section::create( 'packaging', __( 'Упаковка', 'woodev-plugin-framework' ), $packaging->get_owned_setting_ids() );
			}

			if ( null !== $export ) {

				// the carrier's own fields for this section, resolved against ITS handlers (before «Выгрузка заказов» joins them)
				$extra_ids  = $this->resolve_export_section_setting_ids( $handlers, $export );
				$handlers[] = $export;

				// «Обновить статусы сейчас»: only for a carrier that declared a cron hook to refresh statuses with
				$sync = Settings\Status_Sync_Tool::create(
					Admin\Orders\Orders_Registry::instance()->get_plugin_providers( $this ),
					function ( string $message ): void {
						$this->log_error( $message );
					}
				);

				$sections[] = $this->build_export_section( $export, $extra_ids, $sync, $this->collect_section_action_ids( $sections ) );
			}

			// «Дополнительно» is always LAST
			$handlers[] = $advanced;
			$sections[] = \Woodev\Framework\Settings\Settings_Section::create(
				Settings\Advanced_Settings::SECTION_ID,
				__( 'Дополнительно', 'woodev-plugin-framework' ),
				$advanced->get_owned_setting_ids()
			);

			$providers[] = \Woodev\Framework\Settings\Settings_Provider::create_with_sections(
				$this->get_id(),
				$tab_label,
				new \Woodev\Framework\Settings\Composite_Settings_Handler( $this->get_id(), $handlers, $connections ),
				$args,
				...$sections
			);

			return $providers;
		}

		/**
		 * What the carrier adds to the framework's «Выгрузка заказов» section: action buttons, titled cards and a
		 * sentence after the section description. The section is the framework's own, so a carrier cannot contribute a
		 * section under its id — this is the seam for the few things that belong there (CDEK's «Мгновенные
		 * уведомления», say). The carrier's cards follow the framework's «Автоэкспорт», «Документы для печати» and «Статусы
		 * доставки» cards.
		 *
		 * Return an array with any of these keys; the default is none:
		 *
		 * - `actions`     `Settings_Action[]` the buttons, run through the tool REST route of the carrier's tab;
		 * - `groups`      `Settings_Group[]` cards that NAME actions by id ({@see \Woodev\Framework\Settings\Settings_Group});
		 * - `description` `string`           text added after the section description (constrained at the schema boundary).
		 *
		 * A key of another name, a value of the wrong type, or an element that is not a `Settings_Action` /
		 * `Settings_Group` is reported with `_doing_it_wrong()` and dropped, the rest is kept. A group whose id is one
		 * of the framework's cards or repeats an earlier one, and an action whose id the tab already uses, is dropped
		 * the same way. Like the rest of the section, it exists only for a carrier that exports orders.
		 *
		 * A group may also hold FIELDS ({@see \Woodev\Framework\Settings\Settings_Group::with_fields()}) — the way for a carrier
		 * to give its export options a card of their own instead of «Документы для печати». Each field must be one of
		 * {@see self::get_export_section_setting_ids()}: it is rendered once, in the carrier's card, and leaves «Документы для
		 * печати» (which then shows only the ids no carrier card took, and disappears when none is left). Saving and
		 * validation are unchanged — the field stays a setting of the handler that owns it. A field that is not in that list,
		 * or that an earlier carrier card already holds, is reported with `_doing_it_wrong()` and left out of the group. The
		 * carrier's cards follow the framework's, in the order they are returned.
		 *
		 * A `field_actions` entry puts a button beside one of the carrier's fields («Обновить список» beside a select of pickup
		 * points): `setting id => Settings_Action`, as in {@see \Woodev\Framework\Settings\Settings_Section::with_field_actions()}.
		 * The setting must be one of {@see self::get_export_section_setting_ids()}, and the tool id must not repeat an action's.
		 *
		 * @since 2.0.2
		 * @since 2.1.38 Takes `field_actions`.
		 * @since 2.1.40 The buttons may be any {@see \Woodev\Framework\Settings\Settings_Action}.
		 *
		 * @return array{actions?: \Woodev\Framework\Settings\Settings_Action[], groups?: \Woodev\Framework\Settings\Settings_Group[], description?: string, field_actions?: array<string, \Woodev\Framework\Settings\Settings_Action>}
		 */
		protected function get_export_section_extension(): array {
			return [];
		}

		/**
		 * The ids of every action and tool the given sections already carry — what a carrier's «Выгрузка заказов» action
		 * must not reuse, because the REST route finds an action by id across the whole tab.
		 *
		 * @param \Woodev\Framework\Settings\Settings_Section[] $sections the tab's sections built so far.
		 * @return string[]
		 */
		private function collect_section_action_ids( array $sections ): array {

			$ids = [];

			foreach ( $sections as $section ) {
				foreach ( $section->get_runnable_tools() as $action ) {
					$ids[] = $action->get_id();
				}
			}

			return $ids;
		}

		/**
		 * The validated {@see self::get_export_section_extension()}: every key present, wrong shapes dropped.
		 * A group whose id is the framework's own or repeats an earlier entry, and an action whose id the tab already
		 * uses, is dropped with a notice: ids are the key a card is rendered and an action is run by.
		 *
		 * A field a group holds must be one of the carrier's accepted `$extra_ids` and not held by an earlier carrier group;
		 * any other is dropped from the group with a notice (a field belongs to one card).
		 *
		 * @param string[] $reserved_action_ids ids of the actions the tab's other sections (and the framework's own button) already carry.
		 * @param string[] $extra_ids           the carrier's accepted export-section fields.
		 * @return array{actions: \Woodev\Framework\Settings\Settings_Action[], groups: \Woodev\Framework\Settings\Settings_Group[], description: string, field_actions: array<string, \Woodev\Framework\Settings\Settings_Action>}
		 */
		private function resolve_export_section_extension( array $reserved_action_ids, array $extra_ids ): array {

			$claimed   = [];
			$resolved  = [
				'actions'       => [],
				'groups'        => [],
				'description'   => '',
				'field_actions' => [],
			];
			$extension = $this->get_export_section_extension();
			$report    = function ( string $what ): void {
				_doing_it_wrong(
					__CLASS__ . '::get_export_section_extension',
					sprintf( 'Carrier "%1$s": get_export_section_extension() %2$s; it was ignored.', esc_html( $this->get_id() ), esc_html( $what ) ),
					'2.0.2'
				);
			};

			foreach ( $extension as $key => $value ) {

				if ( 'description' === $key ) {
					if ( is_string( $value ) ) {
						$resolved['description'] = $value;
					} else {
						$report( 'description is not a string' );
					}
					continue;
				}

				// resolved after the loop: its ids must also avoid every action's, wherever the two keys sit
				if ( 'field_actions' === $key ) {
					continue;
				}

				$class = [
					'actions' => \Woodev\Framework\Settings\Settings_Action::class,
					'groups'  => \Woodev\Framework\Settings\Settings_Group::class,
				][ $key ] ?? null;

				if ( null === $class ) {
					$report( sprintf( 'has an unknown key "%s"', is_scalar( $key ) ? (string) $key : gettype( $key ) ) );
					continue;
				}

				if ( ! is_array( $value ) ) {
					$report( sprintf( '"%s" is not an array', $key ) );
					continue;
				}

				$taken = 'groups' === $key
					? [ self::EXPORT_AUTO_GROUP_ID, self::EXPORT_LABELS_GROUP_ID, self::EXPORT_DELIVERY_GROUP_ID ]
					: $reserved_action_ids;

				foreach ( $value as $item ) {
					if ( ! $item instanceof $class ) {
						$report( sprintf( 'has a "%1$s" entry that is not a %2$s', $key, $class ) );
						continue;
					}

					if ( in_array( $item->get_id(), $taken, true ) ) {
						$report( sprintf( 'has a "%1$s" entry whose id "%2$s" is already used by the framework or another entry', $key, $item->get_id() ) );
						continue;
					}

					if ( 'groups' === $key ) {
						$own = array_values( array_diff( array_intersect( $item->get_setting_ids(), $extra_ids ), $claimed ) );

						if ( $own !== $item->get_setting_ids() ) {
							$report( sprintf( 'has a "groups" entry "%s" that holds a field which is not in get_export_section_setting_ids() or is held by an earlier group', $item->get_id() ) );
							$item = $item->with_fields( $own );
						}

						$claimed = array_merge( $claimed, $own );
					}

					$taken[]            = $item->get_id();
					$resolved[ $key ][] = $item;
				}
			}

			$taken_ids = $reserved_action_ids;

			foreach ( $resolved['actions'] as $action ) {
				$taken_ids[] = $action->get_id();
			}

			$resolved['field_actions'] = $this->resolve_export_field_actions( $extension['field_actions'] ?? [], $extra_ids, $taken_ids, $report );

			return $resolved;
		}

		/**
		 * The valid entries of the extension's `field_actions`: a `Settings_Action` beside one of the carrier's own fields, with an
		 * id no other button of the tab uses. Everything else is reported and dropped.
		 *
		 * @param mixed    $field_actions the raw entry.
		 * @param string[] $extra_ids     the carrier's accepted export-section fields.
		 * @param string[] $taken_ids     tool ids the tab already uses.
		 * @param \Closure $report        reports what was ignored.
		 * @return array<string, \Woodev\Framework\Settings\Settings_Action> setting id => button.
		 */
		private function resolve_export_field_actions( $field_actions, array $extra_ids, array $taken_ids, \Closure $report ): array {

			if ( ! is_array( $field_actions ) ) {
				$report( '"field_actions" is not an array' );

				return [];
			}

			$resolved = [];

			foreach ( $field_actions as $setting_id => $tool ) {
				if ( ! $tool instanceof \Woodev\Framework\Settings\Settings_Action ) {
					$report( sprintf( 'has a "field_actions" entry that is not a %s', \Woodev\Framework\Settings\Settings_Action::class ) );
					continue;
				}

				if ( ! in_array( $setting_id, $extra_ids, true ) ) {
					$report( sprintf( 'has a "field_actions" entry for "%s", which is not in get_export_section_setting_ids()', $setting_id ) );
					continue;
				}

				if ( in_array( $tool->get_id(), $taken_ids, true ) ) {
					$report( sprintf( 'has a "field_actions" entry whose id "%s" is already used by the framework or another entry', $tool->get_id() ) );
					continue;
				}

				$taken_ids[]             = $tool->get_id();
				$resolved[ $setting_id ] = $tool;
			}

			return $resolved;
		}

		/**
		 * The framework's «Выгрузка заказов» section: cards «Автоэкспорт», «Документы для печати» (the carrier's own fields of
		 * {@see self::get_export_section_setting_ids()} — label format, number of copies) and «Статусы доставки» (the delivered
		 * and cancelled statuses and the refresh button), then the carrier's {@see self::get_export_section_extension()} cards. A card with no member is
		 * left out (the settings page registry omits it), so a carrier without print fields shows no «Документы для печати» and one
		 * without status sync shows «Статусы доставки» without the button.
		 *
		 * The section lists its fields card by card (auto-export, the carrier's fields, delivered and cancelled statuses, then the
		 * fields of the carrier's own cards), because a card renders where its first field is declared. A field that a carrier
		 * card holds is taken out of «Документы для печати» and listed once, with that card.
		 *
		 * @param Settings\Export_Settings                               $export              the framework's export handler.
		 * @param string[]                                               $extra_ids           the carrier's accepted fields.
		 * @param \Woodev\Framework\Shipping\Settings\Shipping_Tool|null $sync                the status-refresh button, or null when the carrier has no cron hook.
		 * @param string[]                                               $reserved_action_ids ids of the actions the tab's other sections carry.
		 * @return \Woodev\Framework\Settings\Settings_Section
		 */
		private function build_export_section( Settings\Export_Settings $export, array $extra_ids, ?\Woodev\Framework\Shipping\Settings\Shipping_Tool $sync, array $reserved_action_ids ): \Woodev\Framework\Settings\Settings_Section {

			$extension = $this->resolve_export_section_extension( null === $sync ? $reserved_action_ids : array_merge( $reserved_action_ids, [ $sync->get_id() ] ), $extra_ids );

			// a field a carrier card holds leaves «Документы для печати»; the card lists them after the framework's cards
			$card_ids  = [];

			foreach ( $extension['groups'] as $carrier_group ) {
				$card_ids = array_merge( $card_ids, $carrier_group->get_setting_ids() );
			}

			$extra_ids = array_values( array_diff( $extra_ids, $card_ids ) );
			$delivered = Settings\Export_Settings::SETTING_STATUS_DELIVERED;
			$cancelled = Settings\Export_Settings::SETTING_STATUS_CANCELLED;
			$auto_ids  = array_values( array_diff( $export->get_owned_setting_ids(), [ $delivered, $cancelled ] ) );
			$has_sync  = null !== $sync;
			$cards     = [];

			$cards[] = \Woodev\Framework\Settings\Settings_Group::create(
				self::EXPORT_AUTO_GROUP_ID,
				__( 'Автоэкспорт', 'woodev-plugin-framework' ),
				__( 'Когда заказ получает один из выбранных ниже статусов, он сам отправляется перевозчику — в фоне, покупатель ничего не ждёт. Вручную заказ можно выгрузить всегда.', 'woodev-plugin-framework' )
			)->with_fields( $auto_ids );

			if ( [] !== $extra_ids ) {
				$cards[] = \Woodev\Framework\Settings\Settings_Group::create(
					self::EXPORT_LABELS_GROUP_ID,
					__( 'Документы для печати', 'woodev-plugin-framework' ),
					__( 'Настройки печати документов перевозчика, которые вы печатаете из заказа: формат этикетки, количество копий.', 'woodev-plugin-framework' )
				)->with_fields( $extra_ids );
			}

			$delivery = \Woodev\Framework\Settings\Settings_Group::create(
				self::EXPORT_DELIVERY_GROUP_ID,
				__( 'Статусы доставки', 'woodev-plugin-framework' ),
				$has_sync
					? __( 'Какой статус получит заказ, когда покупателю вручат посылку или перевозчик отменит отправление. Новые статусы можно запросить у перевозчика сразу, не дожидаясь расписания.', 'woodev-plugin-framework' )
					: __( 'Какой статус получит заказ, когда покупателю вручат посылку или перевозчик отменит отправление.', 'woodev-plugin-framework' )
			)->with_fields( [ $delivered, $cancelled ] );

			$cards[] = $has_sync ? $delivery->with_actions( [ $sync->get_id() ] ) : $delivery;

			$description = $export->get_section_description();

			if ( '' !== $extension['description'] ) {
				$description .= ' ' . $extension['description'];
			}

			$section = \Woodev\Framework\Settings\Settings_Section::create(
				Settings\Export_Settings::SECTION_ID,
				__( 'Выгрузка заказов', 'woodev-plugin-framework' ),
				array_merge( $auto_ids, $extra_ids, [ $delivered, $cancelled ], $card_ids ),
				$description
			);

			$actions = array_merge( $has_sync ? [ $sync ] : [], $extension['actions'] );

			if ( [] !== $actions ) {
				$section = $section->with_actions( $actions );
			}

			if ( [] !== $extension['field_actions'] ) {
				$section = $section->with_field_actions( $extension['field_actions'] );
			}

			return $section->with_groups( array_merge( $cards, $extension['groups'] ) );
		}

		/**
		 * The setting ids of the carrier's OWN contribution that belong in the framework's «Выгрузка заказов»
		 * section, after the framework's own fields — the seam for a carrier's export-process options (CDEK's
		 * «Формат этикеток», say).
		 *
		 * Register the setting in a handler returned by {@see self::get_tab_settings_providers()} as usual, leave
		 * it out of that contribution's own sections, and return its id here. The section is shown only for a
		 * carrier that exports orders; an id that no contributed handler owns, or one the framework section
		 * already owns, is reported with `_doing_it_wrong()` and skipped.
		 *
		 * Default: none.
		 *
		 * @since 2.0.2
		 *
		 * @return string[]
		 */
		protected function get_export_section_setting_ids(): array {
			return [];
		}

		/**
		 * Keeps the ids of {@see self::get_export_section_setting_ids()} that can really be shown.
		 *
		 * @param \Woodev_Abstract_Settings[] $handlers the accepted contributed handlers.
		 * @param Settings\Export_Settings    $export   the framework's export handler.
		 * @return string[]
		 */
		private function resolve_export_section_setting_ids( array $handlers, Settings\Export_Settings $export ): array {

			$resolved = [];

			foreach ( $this->get_export_section_setting_ids() as $setting_id ) {

				$owned = is_string( $setting_id ) && '' !== $setting_id && ! in_array( $setting_id, $export->get_owned_setting_ids(), true );

				if ( $owned ) {
					$owned = false;

					foreach ( $handlers as $handler ) {
						if ( null !== $handler->get_setting( $setting_id ) ) {
							$owned = true;
							break;
						}
					}
				}

				if ( ! $owned ) {
					_doing_it_wrong(
						__METHOD__,
						sprintf(
							'Carrier "%1$s": get_export_section_setting_ids() entry "%2$s" is not a setting of a get_tab_settings_providers() handler (or is one of the framework\'s own export settings); it was ignored.',
							esc_html( $this->get_id() ),
							esc_html( is_string( $setting_id ) ? $setting_id : gettype( $setting_id ) )
						),
						'2.0.2'
					);
					continue;
				}

				$resolved[] = $setting_id;
			}

			return array_values( array_unique( $resolved ) );
		}

		/**
		 * Gets the short carrier name supplied by the first accepted settings contribution.
		 *
		 * The label of Settings_Provider::create_with_sections() is the authoring seam;
		 * the composite tab and delivery emails read this same resolved name. A carrier
		 * without a labelled contribution falls back to its plugin name.
		 *
		 * @since 2.0.2
		 * @return string
		 */
		public function get_carrier_name(): string {
			$providers = $this->get_settings_providers();
			return [] !== $providers ? $providers[0]->get_label() : $this->get_plugin_name();
		}

		/**
		 * The carrier's OWN part of its settings tab: the extension point of
		 * {@see self::get_settings_providers()} (#1014).
		 *
		 * Return `Settings_Provider` descriptors built the usual way
		 * (`Settings_Provider::create_with_sections( $id, $label, $handler, $args, ...$sections )`).
		 * The framework does not register them as tabs: it takes each one's HANDLER and SECTIONS and
		 * merges them into the carrier's single tab, in the order returned and ahead of the framework's
		 * «Выгрузка заказов» section. The descriptor's id is not used. The FIRST accepted contribution's non-empty label is
		 * the carrier's SHORT display name (e.g. «СДЭК»), used for the tab and shipment emails through
		 * get_carrier_name(); no contribution with a label falls back to get_plugin_name(). The first declared `capability`, `legacy_option_key` and `legacy_page` become the
		 * tab's. A descriptor's `supports` flags are DROPPED: the tab carries none. Handlers keep their own
		 * option namespaces — no key moves — but two handlers of one tab must not share a setting id, and
		 * the ids of «Выгрузка заказов» and «Дополнительно» are taken too: a clashing contribution is reported with `_doing_it_wrong()`
		 * and left out of the tab.
		 *
		 * A connection section (`Settings_Section::create_connection()`) works here, a handshake one (no
		 * setting ids) included: its «Проверить подключение» button and status badge are served by the
		 * handler of the descriptor that contributed the section, provided that handler implements `Woodev_Settings_Connection_Test` /
		 * `Woodev_Settings_Connection_Status`; one that does not shows no button.
		 *
		 * Default: none.
		 *
		 * @since 2.0.2
		 *
		 * @return \Woodev\Framework\Settings\Settings_Provider[]
		 */
		protected function get_tab_settings_providers(): array {
			return [];
		}

		/**
		 * Gets all active shipping method instances from WooCommerce shipping zones.
		 *
		 * This is the recommended way to get actual method instances that are
		 * configured and active in shipping zones.
		 *
		 * @since 1.4.0
		 *
		 * @return Shipping_Method[]
		 */
		public function get_active_method_instances(): array {

			$instances = [];

			if ( ! function_exists( 'WC' ) || ! WC()->shipping() ) {
				return $instances;
			}

			$shipping_zones = \WC_Shipping_Zones::get_zones();

			// Add methods from all zones
			foreach ( $shipping_zones as $zone ) {
				foreach ( $zone['shipping_methods'] as $shipping_method ) {
					if ( $shipping_method instanceof Shipping_Method && $this->is_valid_shipping_method_class( get_class( $shipping_method ) ) ) {
						$instances[] = $shipping_method;
					}
				}
			}

			// Add methods from "Rest of the World" zone (zone_id = 0)
			$worldwide_zone = new \WC_Shipping_Zone( 0 );
			foreach ( $worldwide_zone->get_shipping_methods( true ) as $shipping_method ) {
				if ( $shipping_method instanceof Shipping_Method && $this->is_valid_shipping_method_class( get_class( $shipping_method ) ) ) {
					$instances[] = $shipping_method;
				}
			}

			return $instances;
		}

		/**
		 * Add shipping method information to the system status report.
		 *
		 * @since 1.5.0
		 */
		public function add_system_status_information() {

			foreach ( $this->get_shipping_methods() as $method ) {

				if ( ! $method->is_enabled() ) {
					continue;
				}

				include $this->get_shipping_framework_path() . '/admin/views/html-admin-shipping-method-status.php';
			}
		}

		/**
		 * Convenience method to add delayed admin notices, which may depend upon
		 * some setting being saved prior to determining whether to render.
		 *
		 * @since 1.5.0
		 *
		 * @see Woodev_Plugin::add_delayed_admin_notices()
		 */
		public function add_delayed_admin_notices() {

			parent::add_delayed_admin_notices();

			// notices for currency issues
			$this->add_currency_admin_notices();

			// notices for countries issues
			$this->add_countries_admin_notices();

			// add notices about enabled debug logging
			$this->add_debug_setting_notices();

			// the "carrier not configured" warning is the base plugin's own (Woodev_Plugin::add_delayed_admin_notices())

			// add a notice when the active Location Provider is not configured
			// (#375/#377)
			$this->add_location_provider_not_configured_notice();

			// add a notice when the fixed default locality was picked under a
			// provider that is no longer the active one (#410)
			$this->add_default_locality_stale_notice();

			// add a notice when DaData is refusing the store's requests —
			// exhausted balance / daily limit, unconfirmed e-mail or a bad key (#956)
			$this->add_location_provider_access_denied_notice();

			// the licence is not in force / ends soon (#1270)
			$this->add_license_admin_notices();
		}

		/**
		 * Adds the licence notices (#1270), on the two screens a merchant manages the carrier from — its
		 * settings tab and the shipping orders page — and nowhere else.
		 *
		 * - the licence is NOT in force (including: no key entered yet): a persistent error notice, no
		 *   dismiss button — the condition is read live from the signed claim, so it goes away by itself
		 *   the moment the key is saved and the statement refreshes;
		 * - in force, but it ends within {@see License_Gate::EXPIRY_WARNING_DAYS}: a reminder to renew,
		 *   dismissible, and it comes back each week (the week is part of the notice id, so a dismissal
		 *   covers the week it was made in).
		 *
		 * @since 2.0.2
		 *
		 * @return void
		 */
		protected function add_license_admin_notices(): void {

			if ( ! $this->is_license_notice_screen() ) {
				return;
			}

			$link_open = '<a href="' . esc_url( License_Gate::page_url() ) . '">';
			$id_prefix = 'woodev-' . $this->get_id_dasherized() . '-license-';

			if ( ! License_Gate::is_in_force( $this ) ) {

				$has_key = (bool) $this->get_license_instance()->get_license();

				$this->get_admin_notice_handler()->add_admin_notice(
					sprintf(
						/* translators: 1: the plugin name, 2: opening <a> tag to the licence page, 3: closing </a> tag */
						$has_key
							? __( 'Лицензия плагина «%1$s» не действует. Пока она не продлена, способы доставки плагина не показываются покупателям, а выгрузка заказов и отмена заявок у перевозчика недоступны. %2$sПроверьте или продлите лицензию%3$s.', 'woodev-plugin-framework' )
							: __( 'Для плагина «%1$s» не введён лицензионный ключ. Пока его нет, способы доставки плагина не показываются покупателям, а выгрузка заказов и отмена заявок у перевозчика недоступны. %2$sВведите ключ%3$s.', 'woodev-plugin-framework' ),
						$this->get_plugin_name(),
						$link_open,
						'</a>'
					),
					$id_prefix . 'inactive',
					[
						'dismissible'  => false,
						'notice_class' => 'notice-error',
					]
				);

				return;
			}

			$days = License_Gate::days_until_expiry( $this, time() );

			if ( null === $days ) {
				return;
			}

			$this->get_admin_notice_handler()->add_admin_notice(
				sprintf(
					/* translators: 1: number of days, 2: opening <a> tag to the licence page, 3: closing </a> tag, 4: the plugin name */
					__( 'Срок лицензии закончится через %1$d дн. — не забудьте %2$sпродлить%3$s. Плагин: %4$s.', 'woodev-plugin-framework' ),
					$days,
					$link_open,
					'</a>',
					$this->get_plugin_name()
				),
				$id_prefix . 'expires-' . gmdate( 'o-\WW' ),
				[
					'dismissible'  => true,
					'notice_class' => 'notice-warning',
				]
			);
		}

		/**
		 * Whether the current admin screen is one the licence notices belong on (#1270): this carrier's tab on
		 * the Woodev settings page (or its integration settings, while the configuration is still
		 * integration-backed), or the shipping orders page.
		 *
		 * A protected seam: it reads the request, which a unit test cannot set.
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		protected function is_license_notice_screen(): bool {

			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- reads which admin screen this is, changes nothing.
			$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['page'] ) ) : '';
			$tab  = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['tab'] ) ) : '';
			$path = isset( $_GET['path'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['path'] ) ) : '';
			// phpcs:enable WordPress.Security.NonceVerification.Recommended

			if ( 'woodev-settings' === $page ) {
				return $this->get_id() === $tab;
			}

			if ( Admin\Orders\Orders_Registry::PAGE_SLUG === $page ) {
				return true;
			}

			if ( 'wc-admin' === $page ) {
				return '/' . Admin\Orders\Orders_Registry::PAGE_SLUG === $path;
			}

			return $this->is_plugin_settings();
		}

		/**
		 * Adds any currency admin notices.
		 *
		 * Checks if a particular currency is required and not being used and adds a
		 * dismissible admin notice if so.
		 *
		 * @since 1.5.0
		 *
		 * @see Woodev_Payment_Gateway_Plugin::render_admin_notices()
		 */
		protected function add_currency_admin_notices() {

			// report any currency issues
			if ( $this->get_accepted_currencies() ) {

				$suffix              = '';
				$name                = $this->get_plugin_name();
				$accepted_currencies = $this->get_accepted_currencies();

				$message = sprintf(
					_n( '%1$s accepts payment in %2$s only. %3$sConfigure%4$s WooCommerce to accept %2$s to enable this shipping method for checkout.', '%1$s accepts payment in one of %2$s only. %3$sConfigure%4$s WooCommerce to accept one of %2$s to enable this shipping method for checkout.', count( $accepted_currencies ), 'woodev-plugin-framework' ),
					$name,
					'<strong>' . implode( ', ', $accepted_currencies ) . '</strong>',
					'<a href="' . $this->get_general_configuration_url() . '">',
					'</a>'
				);

				$this->get_admin_notice_handler()->add_admin_notice(
					$message,
					'accepted-currency' . $suffix,
					[
						'notice_class' => 'error',
					]
				);

			}
		}

		protected function add_countries_admin_notices() {

			$accepted_countries = $this->get_accepted_countries();

			if ( ! $accepted_countries ) {
				return;
			}

			$store_country = wc_get_base_location()['country'] ?? '';

			if ( $store_country && ! in_array( $store_country, $accepted_countries, true ) ) {

				$message = sprintf(
					/* translators: %1$s - plugin name, %2$s - list of accepted countries, %3$s - opening <a> tag, %4$s - closing </a> tag */
					_n(
						'%1$s поддерживает доставку только в %2$s. %3$sНастройте%4$s WooCommerce для использования поддерживаемой страны.',
						'%1$s поддерживает доставку в одну из следующих стран: %2$s. %3$sНастройте%4$s WooCommerce для использования одной из поддерживаемых стран.',
						count( $accepted_countries ),
						'woodev-plugin-framework'
					),
					$this->get_plugin_name(),
					'<strong>' . implode( ', ', $accepted_countries ) . '</strong>',
					'<a href="' . esc_url( $this->get_general_configuration_url() ) . '">',
					'</a>'
				);

				$this->get_admin_notice_handler()->add_admin_notice(
					$message,
					'accepted-countries',
					[
						'notice_class' => 'error',
					]
				);
			}
		}

		/**
		 * Adds notices about enabled debug logging.
		 *
		 * @since 1.5.0
		 */
		protected function add_debug_setting_notices() {

			if ( ! $this->is_debug_enabled() ) {
				return;
			}

			$message = sprintf(
				/* translators: %1$s - plugin name, %2$s - opening <a> tag, %3$s - closing </a> tag */
				__( 'Внимание! %1$s работает в режиме отладки и записывает данные в лог. Если у вас нет проблем с доставкой, рекомендуем %2$sотключить режим отладки%3$s.', 'woodev-plugin-framework' ),
				$this->get_plugin_name(),
				'<a href="' . esc_url( $this->get_settings_url() ) . '">',
				' &raquo;</a>'
			);

			$this->get_admin_notice_handler()->add_admin_notice(
				$message,
				'debug-in-production',
				[
					'notice_class' => 'notice-warning',
				]
			);
		}

		/**
		 * Whether the carrier is configured — the override point for "not configured".
		 *
		 * Default: the carrier integration's own answer
		 * ({@see Settings\Shipping_Integration::is_configured()}, derived from the credentials it declares);
		 * a carrier without an integration handler needs no keys and reports `true`. A carrier whose
		 * settings live elsewhere, or whose rule is richer (a test mode that counts as configured), overrides
		 * this one method, e.g. `return $this->get_cdek_settings()->is_configured();`.
		 *
		 * While it is `false` the base plugin shows its warning notice
		 * ({@see \Woodev_Plugin::add_not_configured_notice()}) — even with no shipping method added to any
		 * zone yet, since the carrier's credentials are carrier-level, not per method.
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		public function is_configured(): bool {

			$handler = $this->get_integration_handler();

			return null === $handler || $handler->is_configured();
		}

		/**
		 * Whether the carrier's credentials live in its WooCommerce integration rather than in the carrier tab:
		 * it has an integration handler (the source {@see self::is_configured()} reads by default) and contributes
		 * nothing to the composite tab through {@see self::get_tab_settings_providers()}.
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		protected function is_configuration_integration_backed(): bool {
			return null !== $this->get_integration_handler() && [] === $this->get_tab_settings_providers();
		}

		/**
		 * The capability of the carrier's tab: the first one declared by a contribution of
		 * {@see self::get_tab_settings_providers()} (that is how the composite tab takes it, see
		 * {@see self::get_settings_providers()}), else `manage_woocommerce` — a carrier is a WooCommerce plugin.
		 *
		 * Read from the contributions, not from the composite tab itself, so this notice check does not build the
		 * whole tab on every wp-admin page.
		 *
		 * @since 2.0.2
		 *
		 * @return string
		 */
		protected function get_not_configured_notice_capability(): string {

			$declared = null;

			foreach ( $this->get_tab_settings_providers() as $contribution ) {
				if ( $contribution instanceof \Woodev\Framework\Settings\Settings_Provider && null !== $contribution->get_declared_capability() ) {
					$declared = $contribution->get_declared_capability();
					break;
				}
			}

			return \Woodev\Framework\Settings\Settings_Page_Registry::resolve_capability( $declared, true );
		}

		/**
		 * Computes the "location provider not configured" notice — message text
		 * and a stable notice id — or `null` when nothing should be shown right
		 * now (#375/#377).
		 *
		 * Factored out as a PURE decision (touches no `Woodev_Admin_Notice_Handler`,
		 * no hook) from {@see self::add_location_provider_not_configured_notice()}
		 * so it is directly unit-testable via
		 * `( new ReflectionClass( $fixture ) )->newInstanceWithoutConstructor()`
		 * — the same split {@see \Woodev_Test_Credential_Seeder::should_seed()}'s
		 * own docblock documents for its own decision, and the same
		 * `newInstanceWithoutConstructor()` technique
		 * `ShippingPluginNeedsLocationProviderTest` already uses for this class.
		 * PUBLIC (not `protected`) specifically so that test can call it
		 * directly rather than through `ReflectionMethod::invoke()` — the
		 * accessibility half of that would need `ReflectionMethod::setAccessible()`,
		 * deprecated (and a no-op) since PHP 8.1, which this repo's own PHPUnit
		 * config (`failOnRisky="true"`) turns into a hard failure the instant it
		 * prints its deprecation notice.
		 *
		 * Fires only when THIS plugin opted into the Location Provider layer
		 * ({@see self::needs_location_provider()}) AND an active provider is
		 * resolved AND that provider's own {@see \Woodev\Framework\Shipping\Location\Location_Provider::is_configured()}
		 * answers `false` — sibling of the carrier-level {@see self::is_configured()} notice. A provider with ZERO declared fields that
		 * honestly reports `is_configured() === true` (the plan's `test-list`
		 * case) never reaches this far — see
		 * {@see \Woodev\Framework\Shipping\Location\Abstract_Location_Provider::is_configured()}'s
		 * own docblock for why zero declared fields defaults to `true`.
		 *
		 * Deliberately does NOT check {@see self::get_active_method_instances()}
		 * or `is_enabled()` — the Location Provider layer is a single,
		 * fleet-wide, STORE-level concern (one active provider per store, per
		 * {@see \Woodev\Framework\Shipping\Location\Location_Provider_Registry}'s
		 * own class docblock), not a per-method one, so there is no per-instance
		 * enabled/disabled state to gate on here.
		 *
		 * @since 2.0.2
		 *
		 * @return array{message: string, notice_id: string}|null
		 */
		public function location_provider_not_configured_notice(): ?array {

			if ( ! $this->needs_location_provider() ) {
				return null;
			}

			$provider = Location\Location_Provider_Registry::instance()->get_active_provider();

			if ( null === $provider || $provider->is_configured() ) {
				return null;
			}

			$message = sprintf(
				/* translators: %1$s - location provider name, %2$s - opening <a> tag, %3$s - closing </a> tag */
				__( 'Провайдер локаций «%1$s» не настроен. Пожалуйста, %2$sукажите ключи%3$s — иначе подсказки по адресам и населённым пунктам работать не будут.', 'woodev-plugin-framework' ),
				$provider->get_name(),
				'<a href="' . esc_url( $this->get_settings_url() ) . '">',
				' &raquo;</a>'
			);

			return [
				'message'   => $message,
				// Keyed by PROVIDER id, not by plugin/method id: the Location
				// Provider layer is shared by the whole fleet (one active
				// provider per store). The registry claims this id once per
				// request before a plugin-specific handler registers it.
				'notice_id' => 'location-provider-' . $provider->get_id() . '-not-configured',
			];
		}

		/**
		 * Adds an admin notice when the active Location Provider is not
		 * configured (#375/#377) — the Location Provider layer's counterpart to
		 * {@see \Woodev_Plugin::add_not_configured_notice()}'s carrier-level notice.
		 *
		 * Dismissible (unlike the carrier-level notice, which clears itself): an operator who has SEEN the warning and is deliberately
		 * postponing configuration should not be renagged on every admin page
		 * load — {@see \Woodev_Admin_Notice_Handler::should_display_notice()}
		 * still forces it back on THIS plugin's own settings page regardless
		 * (`always_show_on_settings`, the handler's own default), which is
		 * exactly where the merchant would go to actually fix it. Shown on
		 * every wp-admin screen the handler itself already renders on
		 * (`admin_notices`, `manage_woocommerce`-gated) — no narrower scope:
		 * an unconfigured location provider affects checkout everywhere, not
		 * one settings screen, so hiding it outside that one screen would
		 * under-warn.
		 *
		 * @since 2.0.2
		 *
		 * @return void
		 */
		protected function add_location_provider_not_configured_notice(): void {

			$notice = $this->location_provider_not_configured_notice();

			if ( null === $notice ) {
				return;
			}

			if ( ! Location\Location_Provider_Registry::instance()->claim_notice_id( $notice['notice_id'] ) ) {
				return;
			}

			$this->get_admin_notice_handler()->add_admin_notice(
				$notice['message'],
				$notice['notice_id'],
				[
					'notice_class' => 'notice-warning',
				]
			);
		}

		/**
		 * Adds an admin notice when the store's FIXED default-locality record was
		 * picked under a provider that is no longer the active one (#410) — the
		 * Location Provider layer's admin-notice counterpart to
		 * {@see \Woodev\Framework\Shipping\Location\Location_Provider_Registry::apply_default_locality_status_note()}'s
		 * settings-page description note, which a merchant who switched
		 * providers OUTSIDE the settings form (`wp option update`, plugin
		 * deactivation, a direct-SQL migration) never sees.
		 *
		 * Scoped to Woodev admin pages only ({@see \Woodev_Admin_Pages::is_woodev_page()})
		 * — the operator's deliberate middle-loudness choice (#410): loud enough
		 * that a merchant working the Woodev settings surfaces meets it, but not
		 * global across every wp-admin screen the way
		 * {@see self::add_location_provider_not_configured_notice()} is, since an
		 * unconfigured provider blocks checkout everywhere while a stale fixed
		 * pick merely may not suit the currently-active provider.
		 *
		 * NON-dismissible, unlike {@see self::add_location_provider_not_configured_notice()}:
		 * the underlying condition is computed LIVE
		 * ({@see \Woodev\Framework\Shipping\Location\Location_Provider_Registry::default_locality_stale_notice()}),
		 * so the notice disappears by itself the instant the merchant re-picks
		 * the record or the active provider changes back — a dismiss flag in
		 * user meta would only let a merchant permanently hide a condition that
		 * is still true.
		 *
		 * @since 2.0.2
		 *
		 * @return void
		 */
		protected function add_default_locality_stale_notice(): void {

			if ( ! $this->needs_location_provider() ) {
				return;
			}

			if ( ! \Woodev_Admin_Pages::is_woodev_page() ) {
				return;
			}

			$notice = Location\Location_Provider_Registry::instance()->default_locality_stale_notice();

			if ( null === $notice ) {
				return;
			}

			if ( ! Location\Location_Provider_Registry::instance()->claim_notice_id( $notice['notice_id'] ) ) {
				return;
			}

			$this->get_admin_notice_handler()->add_admin_notice(
				$notice['message'],
				$notice['notice_id'],
				[
					'dismissible'  => false,
					'notice_class' => 'notice-warning',
				]
			);
		}

		/**
		 * Decides whether the merchant should be told that DaData is refusing the
		 * store's requests (#956) — the active-provider counterpart to
		 * {@see self::location_provider_not_configured_notice()}.
		 *
		 * DaData signals an exhausted balance or daily limit with HTTP 403, the
		 * same status it uses for an unknown key and an unconfirmed e-mail (it has
		 * no 402), so the message names all three causes unless the balance API pins one down (#1060).
		 * A zero balance is NOT read as «out of funds»: the free tariff always reports 0 ₽ and limits
		 * suggestions by a daily quota, so that text names the unconfirmed e-mail and the daily limit (#1505).
		 * A pure decision over {@see \Woodev\Framework\Shipping\Location\Providers\Dadata_Api_Client::is_access_denied()};
		 * public for the same reason as its sibling.
		 *
		 * @since 2.0.2
		 *
		 * @return array{message: string, notice_id: string}|null
		 */
		public function location_provider_access_denied_notice(): ?array {

			if ( ! $this->needs_location_provider() ) {
				return null;
			}

			$provider = Location\Location_Provider_Registry::instance()->get_active_provider();

			if ( null === $provider || Location\Providers\Dadata_Provider::PROVIDER_ID !== $provider->get_id() ) {
				return null;
			}

			if ( ! Location\Providers\Dadata_Api_Client::is_access_denied() ) {
				return null;
			}

			$message = $this->build_access_denied_message(
				$provider instanceof Location\Providers\Dadata_Provider ? $provider->get_access_denied_cause() : Location\Providers\Dadata_Provider::CAUSE_UNKNOWN
			);

			return [
				'message'   => $message,
				// Keyed by PROVIDER id — the layer is fleet-wide, see the
				// not-configured notice above.
				'notice_id' => 'location-provider-' . $provider->get_id() . '-access-denied',
			];
		}

		/**
		 * The merchant text of the DaData-refusing notice for a cause the balance API
		 * named (#1060), or the three-cause text when the cause is not known (#956).
		 *
		 * @since 2.0.2
		 *
		 * @param string $cause One of the {@see \Woodev\Framework\Shipping\Location\Providers\Dadata_Provider} `CAUSE_*` constants.
		 *
		 * @return string
		 */
		private function build_access_denied_message( string $cause ): string {

			$account  = '<a href="https://dadata.ru/profile/" target="_blank" rel="noopener noreferrer">';
			$settings = '<a href="' . esc_url( $this->get_settings_url() ) . '">';

			switch ( $cause ) {
				case Location\Providers\Dadata_Provider::CAUSE_BALANCE_EXHAUSTED:
					return sprintf(
						/* translators: %1$s - opening <a> tag to the DaData account, %2$s - closing </a> tag */
						__( 'DaData отклонил запросы магазина (ответ 403), поэтому подсказки адресов при оформлении заказа не работают — покупатели вводят адрес вручную. Баланс счёта DaData равен 0 ₽: на бесплатном тарифе это норма, подсказки там ограничены дневным лимитом, а не деньгами. Скорее всего, не подтверждена почта аккаунта или исчерпан дневной лимит запросов — проверьте это в %1$sличном кабинете DaData%2$s. Если у вас платный тариф, пополните баланс там же. Уведомление исчезнет после первого успешного запроса подсказок к DaData.', 'woodev-plugin-framework' ),
						$account,
						'</a>'
					);

				case Location\Providers\Dadata_Provider::CAUSE_KEYS_REJECTED:
					return sprintf(
						/* translators: %1$s - opening <a> tag to the plugin settings, %2$s - opening <a> tag to the DaData account, %3$s - closing </a> tag */
						__( 'DaData не принимает ключи магазина, поэтому подсказки адресов при оформлении заказа не работают — покупатели вводят адрес вручную. Проверьте, что %1$sключи в настройках%3$s указаны верно, а почта аккаунта подтверждена в %2$sличном кабинете DaData%3$s. Уведомление исчезнет после первого успешного запроса подсказок к DaData.', 'woodev-plugin-framework' ),
						$settings,
						$account,
						'</a>'
					);

				case Location\Providers\Dadata_Provider::CAUSE_BALANCE_POSITIVE:
					return sprintf(
						/* translators: %1$s - opening <a> tag to the DaData account, %2$s - closing </a> tag */
						__( 'DaData отклонил запросы магазина (ответ 403), хотя средства на счёте есть, поэтому подсказки адресов при оформлении заказа не работают — покупатели вводят адрес вручную. Скорее всего, исчерпан бесплатный дневной лимит запросов или доступ ограничен для аккаунта: посмотрите %1$sлимиты и статус аккаунта в личном кабинете DaData%2$s. Уведомление исчезнет после первого успешного запроса подсказок к DaData.', 'woodev-plugin-framework' ),
						$account,
						'</a>'
					);

				default:
					return sprintf(
						/* translators: %1$s - opening <a> tag to the DaData account, %2$s - opening <a> tag to the plugin settings, %3$s - closing </a> tag */
						__( 'DaData отклонил запросы магазина (ответ 403), поэтому подсказки адресов при оформлении заказа не работают — покупатели вводят адрес вручную. Чаще всего это значит, что на счёте DaData закончились средства или исчерпан дневной лимит: %1$sпополните баланс в личном кабинете DaData%3$s. Также проверьте, что почта аккаунта подтверждена, а %2$sключи в настройках%3$s указаны верно. Уведомление исчезнет после первого успешного запроса подсказок к DaData.', 'woodev-plugin-framework' ),
						$account,
						$settings,
						'</a>'
					);
			}
		}

		/**
		 * Adds the DaData-refusing-requests admin notice (#956).
		 *
		 * NON-dismissible and self-clearing: the underlying state is dropped by the
		 * next successful DaData answer, and a dismiss flag in user meta would keep
		 * a repeat outage hidden from a merchant who dismissed the first one. Shown
		 * on every admin screen the handler renders on — a dead suggestions box
		 * hurts checkout everywhere, like the not-configured notice.
		 *
		 * @since 2.0.2
		 *
		 * @return void
		 */
		protected function add_location_provider_access_denied_notice(): void {

			$notice = $this->location_provider_access_denied_notice();

			if ( null === $notice ) {
				return;
			}

			if ( ! Location\Location_Provider_Registry::instance()->claim_notice_id( $notice['notice_id'] ) ) {
				return;
			}

			$this->get_admin_notice_handler()->add_admin_notice(
				$notice['message'],
				$notice['notice_id'],
				[
					'dismissible'  => false,
					'notice_class' => 'notice-error',
				]
			);
		}

		/**
		 * Checks whether the plugin declares support for a plugin-scoped feature.
		 *
		 * Host-facing extension surface: a host plugin passes plugin-wide capability
		 * flags via the `supports` constructor arg and queries them here. This is the
		 * plugin-level counterpart to the per-method capability surface on
		 * {@see Shipping_Method::supports()} (cf. the per-gateway vs per-plugin scope
		 * split on Woodev_Payment_Gateway_Plugin). The framework ships no plugin-scoped
		 * FEATURE_* constants of its own; the vocabulary is defined by the host plugin.
		 *
		 * @since 1.5.0
		 *
		 * @param string $feature feature flag declared via the `supports` constructor arg
		 * @return bool
		 */
		public function supports( string $feature ): bool {
			return in_array( $feature, $this->supports, true );
		}

		/**
		 * Gets the plugin settings URL: the carrier's own tab on the Woodev settings page (tab id = the plugin id,
		 * every carrier has one — see {@see self::get_settings_providers()}), or the WooCommerce integration page
		 * while the configuration is still integration-backed ({@see self::is_configuration_integration_backed()}).
		 *
		 * @since 1.5.0
		 * @since 2.0.27 The carrier's tab on `woodev-settings`, not the WooCommerce integration page.
		 *
		 * @param string|null $plugin_id unused
		 * @return string
		 */
		public function get_settings_url( $plugin_id = null ): string {

			if ( $this->is_configuration_integration_backed() ) {
				return add_query_arg(
					[
						'page'    => 'wc-settings',
						'tab'     => 'integration',
						'section' => $this->get_id(),
					],
					admin_url( 'admin.php' )
				);
			}

			return \Woodev\Framework\Settings\Settings_Page_Registry::get_tab_url( $this->get_id() );
		}

		/**
		 * Checks if the current page is the plugin settings page.
		 *
		 * @since 1.5.0
		 *
		 * @return bool
		 */
		public function is_plugin_settings(): bool {
			return isset( $_GET['page'] ) && 'wc-settings' === $_GET['page']
				&& isset( $_GET['tab'] ) && 'integration' === $_GET['tab']
				&& isset( $_GET['section'] ) && $this->get_id() === $_GET['section'];
		}

		/**
		 * Adds the given shipping method id and shipping method class name as an available shipping method
		 * supported by this plugin
		 *
		 * @since 1.5.0
		 *
		 * @param string $shipping_method_id the shipping method identifier
		 * @param string $class_name the corresponding shipping method class name
		 */
		public function add_shipping_method( string $shipping_method_id, string $class_name ) {

			$this->methods[ $shipping_method_id ] = [
				'class_name'      => $class_name,
				'shipping_method' => null,
			];
		}

		/**
		 * Gets all supported shipping method class names
		 *
		 * @since 1.5.0
		 *
		 * @return array of string shipping method class names
		 */
		public function get_shipping_method_class_names(): array {

			$this->assert( ! empty( $this->methods ) );

			$shipping_method_class_names = [];

			foreach ( $this->methods as $method ) {
				$shipping_method_class_names[] = $method['class_name'];
			}

			return $shipping_method_class_names;
		}

		/**
		 * Gets the shipping method class name for the given shipping method id
		 *
		 * @since 1.5.0
		 *
		 * @param string $shipping_method_id the shipping method identifier
		 * @return string shipping method class name
		 */
		public function get_shipping_method_class_name( string $shipping_method_id ): string {

			$this->assert( isset( $this->methods[ $shipping_method_id ]['class_name'] ) );

			return $this->methods[ $shipping_method_id ]['class_name'];
		}

		/**
		 * Gets all supported gateway objects
		 *
		 * @since 1.5.0
		 *
		 * @return Shipping_Method[]
		 */
		public function get_shipping_methods(): array {

			$this->assert( ! empty( $this->methods ) );

			$shipping_methods = [];

			foreach ( $this->get_shipping_method_ids() as $shipping_method_id ) {
				$shipping_methods[] = $this->get_shipping_method( $shipping_method_id );
			}

			return $shipping_methods;
		}

		/**
		 * Adds the given $shipping_method to the internal shipping methods store
		 *
		 * A shipping method constructed before its id went through
		 * {@see self::add_shipping_method()} (a test, or any caller that builds a
		 * `Shipping_Method` outside the normal `register_shipping_methods()` flow) used to
		 * leave a HALF-ENTRY behind — only `shipping_method` set, no `class_name` — because
		 * this method blindly wrote into `$this->methods[ $shipping_method_id ]` regardless
		 * of whether that id already existed. {@see self::get_shipping_method_class_names()}
		 * then read the missing key unguarded (warning + `null` in the result).
		 *
		 * Fixed at this end (the writer), not the reader: for an id with no entry yet, the
		 * class name is read straight off the instance via `get_class()`, so the record this
		 * creates is complete from the start. For an id `add_shipping_method()` already
		 * registered, this keeps its existing `class_name` and only (re)sets the cached
		 * instance, same as before.
		 *
		 * @since 1.5.0
		 * @since 2.0.2 #818: fills `class_name` from `get_class( $shipping_method )` when the
		 *              id has no entry yet, instead of leaving one with no `class_name`.
		 *
		 * @param string          $shipping_method_id  the shipping method identifier
		 * @param  Shipping_Method $shipping_method the shipping method object instance
		 * @return void
		 */
		public function set_shipping_method( string $shipping_method_id, Shipping_Method $shipping_method ) {

			if ( ! isset( $this->methods[ $shipping_method_id ]['class_name'] ) ) {
				$this->methods[ $shipping_method_id ]['class_name'] = get_class( $shipping_method );
			}

			$this->methods[ $shipping_method_id ]['shipping_method'] = $shipping_method;
		}

		/**
		 * Returns the identified shipping method object
		 *
		 * @param string|null $shipping_method_id  optional shipping_method identifier, defaults to first shipping method
		 *
		 * @return Shipping_Method the shipping method object
		 * @since 1.5.0
		 */
		public function get_shipping_method( ?string $shipping_method_id = null ): Shipping_Method {

			// default to first shipping method
			if ( is_null( $shipping_method_id ) ) {
				reset( $this->methods );
				$shipping_method_id = key( $this->methods );
			}

			if ( empty( $this->methods[ $shipping_method_id ]['shipping_method'] ) ) {

				// instantiate and cache
				$shipping_method_class_name = $this->get_shipping_method_class_name( $shipping_method_id );
				$this->set_shipping_method( $shipping_method_id, new $shipping_method_class_name() );
			}

			return $this->methods[ $shipping_method_id ]['shipping_method'];
		}

		/**
		 * Returns true if the plugin supports this shipping method
		 *
		 * @param string $shipping_method_id  the shipping method identifier
		 *
		 * @return boolean true if the plugin has this shipping method available, false otherwise
		 * @since 1.5.0
		 */
		public function has_shipping_method( string $shipping_method_id ): bool {
			return isset( $this->methods[ $shipping_method_id ] );
		}

		/**
		 * Returns all available shipping method ids for the plugin
		 *
		 * @since 1.5.0
		 *
		 * @return array of shipping method id strings
		 */
		public function get_shipping_method_ids(): array {

			$this->assert( ! empty( $this->methods ) );

			return array_keys( $this->methods );
		}

		// ---- Subsystem accessors ----

		/**
		 * Declares whether this plugin needs the framework's Location Provider layer
		 * (Task 3; spec §4.1).
		 *
		 * Default `false` — the layer stays completely inert for a plugin that never
		 * overrides this. A plugin that consumes checkout locality/address data
		 * (region/settlement/address suggestions) overrides this to `true`, which
		 * opens {@see Location\Location_Provider_Registry}'s activation gate for the
		 * WHOLE fleet (see {@see self::add_hooks()}, where this is consulted) — the
		 * same "one plugin's declaration turns on a shared service" shape as
		 * {@see \Woodev_Plugin::init_settings_page()} registering with
		 * `Settings_Page_Registry`. A plugin that returns `true` here MUST also
		 * override {@see self::get_location_adapter()} (Task 5) once that seam
		 * exists — the adapter is a mandatory obligation, not optional, per spec
		 * §4.3.
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		public function needs_location_provider(): bool {
			return false;
		}

		/**
		 * Gets this plugin's adapter for the Location Provider layer (Task 5;
		 * spec §4.3): the per-plugin translator from a neutral
		 * {@see Location\Location_Record} into this plugin's own carrier
		 * identity (`city_code`, `geo_id`, a ФИАС-derived id, a postal index —
		 * whatever the carrier's own API needs).
		 *
		 * Default `null` — but that default is only a valid answer for a plugin
		 * that also returns `false` from {@see self::needs_location_provider()}.
		 * A plugin that opts INTO the layer (`needs_location_provider() ===
		 * true`) MUST override this to return a real adapter: it is a MANDATORY
		 * obligation, not an optional extension point, exactly like every
		 * participating plugin — including the one that brought the active
		 * provider — must supply one (spec §4.3: "Minimum for a not-yet-written
		 * plugin: one adapter + the declaration. No fields, no cascade, no UI
		 * work."). A plugin that opts in but leaves this at the default is a
		 * plugin bug; {@see Location\Location_Resolution_Cache::resolve_for()}
		 * reports it via `_doing_it_wrong()` the first time resolution is
		 * actually attempted, rather than this getter throwing itself — the
		 * getter has no way to know at call time whether it is being asked
		 * for informational purposes or as part of an actual resolution.
		 *
		 * @since 2.0.2
		 *
		 * @return Location\Location_Adapter|null
		 */
		public function get_location_adapter(): ?Location\Location_Adapter {
			return null;
		}

		/**
		 * Reports, with `_doing_it_wrong()`, a plugin that declares only half of the Location Provider layer.
		 *
		 * The layer has three parts a plugin must state together: {@see self::get_location_adapter()},
		 * {@see self::needs_location_provider()} and the three `Field::source_location()` checkout fields
		 * (region, settlement, address). Missing either of the last two leaves the layer closed on a site where
		 * that plugin is the ONLY Woodev plugin — no «Локация» section, no cascade, no address hints — while a
		 * fleet that holds a second, correctly declared plugin opens it for everyone and hides the mistake.
		 *
		 * Two cases are reported, each as a developer notice only (production behaviour is unchanged):
		 *
		 * 1. The plugin overrides `get_location_adapter()` but `needs_location_provider()` is `false`. The override
		 *    is detected by reflection, never by calling the getter — an adapter getter can build an API client.
		 * 2. The plugin opted in, yet its checkout handler does not declare ALL THREE `source_location()` levels
		 *    (region, settlement, address); the notice names the missing ones. A plugin without a checkout
		 *    handler is left alone.
		 *
		 * Called once from {@see self::add_hooks()}, at the point where the checkout handler — and so its declared
		 * fields — is known.
		 *
		 * @since 2.0.9
		 *
		 * @internal Wired from {@see self::add_hooks()}; public only so the unit tests can reach it.
		 *
		 * @param Checkout\Checkout_Handler|null $checkout_handler This plugin's checkout handler, if it has one.
		 *
		 * @return void
		 */
		public function report_half_declared_location_layer( ?Checkout\Checkout_Handler $checkout_handler ): void {

			if ( ! $this->needs_location_provider() ) {
				if ( ( new \ReflectionMethod( $this, 'get_location_adapter' ) )->getDeclaringClass()->getName() !== self::class ) {
					_doing_it_wrong(
						__METHOD__,
						sprintf(
							'Shipping plugin "%s" overrides get_location_adapter() but needs_location_provider() returns false, so the Location Provider layer stays closed when it is the only Woodev plugin on the site; override needs_location_provider() to return true.',
							esc_html( (string) $this->get_id() )
						),
						'2.0.9'
					);
				}

				return;
			}

			if ( null === $checkout_handler ) {
				return;
			}

			$declared = [];
			foreach ( $checkout_handler->get_fields()->get_fields() as $field ) {
				if ( 'location' === ( $field['source_kind'] ?? null ) && isset( $field['location_level'] ) ) {
					$declared[] = $field['location_level'];
				}
			}

			$missing = array_values( array_diff( Location\Location_Record::LEVELS, $declared ) );
			if ( [] === $missing ) {
				return;
			}

			_doing_it_wrong(
				__METHOD__,
				sprintf(
					'Shipping plugin "%s" declares needs_location_provider() but its checkout handler has no field declared with Field::source_location() for the %s level(s), so there is no complete locality cascade or address hint; declare the region, settlement and address fields.',
					esc_html( (string) $this->get_id() ),
					implode( ', ', $missing )
				),
				'2.0.9'
			);
		}

		/**
		 * Gets the Location Provider layer's service façade, building it on
		 * first use (Task 6; spec §4.1).
		 *
		 * {@see Location\Location_Service} is the single entry point every
		 * other framework layer (REST, checkout config, pickup) uses to talk
		 * to the layer — it composes {@see Location\Location_Provider_Registry::instance()}
		 * (the shared fleet-wide singleton Task 3 owns), a fresh
		 * {@see Location\Customer_Location_Store} and a fresh
		 * {@see Location\Location_Resolution_Cache}, and reimplements none of
		 * them. Unlike {@see self::get_location_adapter()} above (a per-plugin
		 * OBLIGATION a host plugin overrides), this is a framework-owned
		 * subsystem every plugin shares one instance of PER PLUGIN OBJECT —
		 * same lazily-built-and-cached shape as
		 * {@see self::get_map_provider_registry()}, not the
		 * declare-into-a-shared-registry shape {@see self::add_hooks()} uses
		 * for {@see Location\Location_Provider_Registry::declare_needed()}.
		 *
		 * @since 2.0.2
		 *
		 * @return Location\Location_Service
		 */
		public function get_location_service(): Location\Location_Service {

			if ( ! $this->location_service instanceof Location\Location_Service ) {
				$this->location_service = new Location\Location_Service();
			}

			return $this->location_service;
		}

		/**
		 * Gets the map-provider registry, building it on first use.
		 *
		 * The framework registers no default provider — neither
		 * {@see Map\Yandex_Map_Provider} nor {@see Map\Embedded_Map_Provider}. An earlier
		 * revision of this method registered `Yandex_Map_Provider` by default on the theory
		 * that its constructor was fully defaulted; that is no longer true. The fallback API
		 * key is now a REQUIRED constructor argument (a plugin obligation, not a framework
		 * one — see that class's docblock), so the framework literally cannot construct one
		 * without plugin-supplied data. Every host plugin registers whichever provider(s) it
		 * uses; see {@see Map\Map_Provider_Registry::register()} — a re-registered id
		 * overrides the previous one.
		 *
		 * @since 1.5.0
		 *
		 * @return Map\Map_Provider_Registry
		 */
		public function get_map_provider_registry(): Map\Map_Provider_Registry {

			if ( ! $this->map_provider_registry instanceof Map\Map_Provider_Registry ) {
				$this->map_provider_registry = new Map\Map_Provider_Registry();
			}

			return $this->map_provider_registry;
		}

		/**
		 * Gets the checkout handler.
		 *
		 * The framework ships only the checkout backbone ({@see Checkout\Checkout_Handler});
		 * a host plugin overrides this to return its concrete §8 checkout field handler.
		 * Defaults to none.
		 *
		 * @since 1.5.0
		 *
		 * @return Checkout\Checkout_Handler|null
		 */
		public function get_checkout_handler(): ?Checkout\Checkout_Handler {
			return null;
		}

		/**
		 * Gets the pickup handler.
		 *
		 * The framework builds none itself: a host plugin that constructs a
		 * {@see Pickup\Pickup_Handler} overrides this to return it, which lets the admin order
		 * wizard (#710) persist a chosen pickup point through the SAME handler the checkout uses.
		 * Defaults to none — the wizard then stores the point id only, as a checkout without
		 * full-point persistence does.
		 *
		 * @since 2.0.2
		 *
		 * @return Pickup\Pickup_Handler|null
		 */
		public function get_pickup_handler(): ?Pickup\Pickup_Handler {
			return null;
		}

		/**
		 * Gets the admin bootstrap.
		 *
		 * A host plugin overrides this to return its {@see Admin\Shipping_Admin}, built
		 * from its own order/warehouse handlers and admin pages. Defaults to none.
		 *
		 * @since 1.5.0
		 *
		 * @return Admin\Shipping_Admin|null
		 */
		public function get_shipping_admin(): ?Admin\Shipping_Admin {
			return null;
		}

		/**
		 * Gets the inbound webhook handler.
		 *
		 * {@see Order\Abstract_Webhook_Handler} is abstract and bound to host-supplied
		 * REST namespace/route + signature verification, so a host plugin overrides this
		 * to return its concrete handler. Defaults to none (a carrier without an inbound
		 * webhook — e.g. outbound-only yandex — simply leaves it unset).
		 *
		 * @since 1.5.0
		 *
		 * @return Order\Abstract_Webhook_Handler|null
		 */
		public function get_webhook_handler(): ?Order\Abstract_Webhook_Handler {
			return null;
		}

		/**
		 * Gets the plugin version to be used by any internal scripts.
		 *
		 * This normally corresponds to the plugin version, but can be overridden when debug mode is used.
		 * In that case `time()` will be used to force cache bursting.
		 *
		 * @since 1.5.0
		 *
		 * @return string
		 */
		public function get_assets_version(): string {
			return $this->is_debug_enabled() || ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ? time() : parent::get_assets_version();
		}

		/**
		 * Whether the merchant switched «Логирование» on (`enable_debug` of {@see Settings\Advanced_Settings}).
		 *
		 * Off (the default): only errors reach the log. On: also the debug lines ({@see self::log_debug()}) and the
		 * carrier API requests and responses ({@see self::log_api_request()}). `WP_DEBUG` does not switch it on.
		 * There is ONE stored key, `enable_debug` — the old `debug_mode` of the integration option is gone.
		 *
		 * @since 1.5.0
		 * @since 2.0.2 Reads the «Дополнительно» setting instead of the integration option's `debug_mode`, and no
		 *              longer falls back to `WP_DEBUG`.
		 *
		 * @return bool True if debug logging is enabled, false otherwise.
		 */
		public function is_debug_enabled(): bool {
			return $this->get_advanced_settings()->is_logging_enabled();
		}

		/**
		 * Writes a debug line at the DEBUG level — to the log only while «Логирование» is on. A failure goes to
		 * {@see self::log_error()}, which always writes.
		 *
		 * @since 2.0.2
		 *
		 * @param string      $message The line.
		 * @param string|null $log_id  Optional log id to segment the files by, defaults to the plugin id.
		 * @return void
		 */
		public function log_debug( $message, $log_id = null ): void {
			if ( $this->is_debug_enabled() ) {
				$this->log_at_level( 'debug', (string) $message, $log_id );
			}
		}

		/**
		 * Writes a failure at the ERROR level, whatever «Логирование» says.
		 *
		 * The inherited {@see self::log()} writes at WooCommerce's default NOTICE severity, which a shop that
		 * raised the logging threshold to «Error» silently drops — so a failure belongs here, not there.
		 *
		 * @since 2.0.2
		 *
		 * @param string      $message What failed. Foreign text (an exception message) must be redacted first.
		 * @param string|null $log_id  Optional log id to segment the files by, defaults to the plugin id.
		 * @return void
		 */
		public function log_error( $message, $log_id = null ): void {
			$this->log_at_level( 'error', (string) $message, $log_id );
		}

		/**
		 * Writes a line to the WooCommerce log at an explicit severity, keeping the log source id.
		 *
		 * @param string      $level   A `WC_Log_Levels` level: `error`, `debug`, …
		 * @param string      $message The line.
		 * @param string|null $log_id  Log source id, defaults to the plugin id.
		 * @return void
		 */
		private function log_at_level( string $level, string $message, $log_id ): void {
			$this->logger()->log( $level, $message, [ 'source' => is_string( $log_id ) && '' !== $log_id ? $log_id : $this->get_id() ] );
		}

		/**
		 * The carrier API broadcast reaches the log only: {@see self::log_api_request()} is the one framework
		 * consumer, and it writes through {@see self::log_debug()} to the WooCommerce logger — no notice,
		 * no screen. Opts in to the partial masks (start, `****`, end) in that broadcast.
		 *
		 * @since 2.0.2
		 *
		 * @return bool
		 */
		public function is_api_broadcast_log_only(): bool {
			return true;
		}

		/**
		 * Logs a carrier API request and its response at the DEBUG level — only while «Логирование» is on.
		 *
		 * @since 2.0.2
		 *
		 * @param array       $request  Request data.
		 * @param array       $response Response data.
		 * @param string|null $log_id   Log to write the data to.
		 * @return void
		 */
		public function log_api_request( $request, $response, $log_id = null ) {

			if ( ! $this->is_debug_enabled() ) {
				return;
			}

			$this->log_debug( "Запрос\n" . $this->get_api_log_message( $request ), $log_id );

			if ( ! empty( $response ) ) {
				$this->log_debug( "Ответ\n" . $this->get_api_log_message( $response ), $log_id );
			}
		}

		// ---- Paths ----

		/**
		 * Gets the shipping framework path without trailing slash.
		 *
		 * @since 1.5.0
		 *
		 * @return string
		 */
		public function get_shipping_framework_path(): string {
			return untrailingslashit( plugin_dir_path( __FILE__ ) );
		}

		/**
		 * Gets the shipping framework assets URL without trailing slash.
		 *
		 * @since 1.5.0
		 *
		 * @return string
		 */
		public function get_shipping_framework_assets_url(): string {
			return untrailingslashit( plugins_url( '/assets', __FILE__ ) );
		}

		/**
		 * Gets the accepted currencies.
		 *
		 * @since 1.5.0
		 *
		 * @return array
		 */
		public function get_accepted_currencies(): array {
			/**
			 * Shipping Plugin Accepted Currencies Filter.
			 *
			 * Allow actors to filter accepted currencies.
			 *
			 * A return that is not an array is discarded and the plugin's own
			 * configured currencies are returned instead — this method's `array`
			 * return type makes any other return a fatal `TypeError`.
			 *
			 * @since 1.5.0
			 * @since 2.0.2 A non-array return is discarded; the pre-filter
			 *              currencies are returned instead of trusting the
			 *              return's type.
			 *
			 * @param array $currencies Accepted currency codes
			 * @param Shipping_Plugin $plugin Plugin instance
			 */
			$filtered_currencies = apply_filters( sprintf( 'woodev_shipping_plugin_%s_accepted_currencies', $this->get_id_underscored() ), $this->currencies, $this );

			return is_array( $filtered_currencies ) ? $filtered_currencies : $this->currencies;
		}

		/**
		 * Gets the accepted countries.
		 *
		 * @since 1.5.0
		 *
		 * @return array
		 */
		public function get_accepted_countries(): array {
			/**
			 * Shipping Plugin Accepted Countries Filter.
			 *
			 * Allow actors to filter accepted countries.
			 *
			 * A return that is not an array is discarded and the plugin's own
			 * configured countries are returned instead — this method's `array`
			 * return type makes any other return a fatal `TypeError`, and this
			 * getter sits on the checkout availability path
			 * ({@see \Woodev\Framework\Shipping\Shipping_Method::is_available_for_package()}).
			 *
			 * @since 1.5.0
			 * @since 2.0.2 A non-array return is discarded; the pre-filter
			 *              countries are returned instead of trusting the return's
			 *              type.
			 *
			 * @param array $countries Accepted country codes
			 * @param Shipping_Plugin $plugin Plugin instance
			 */
			$filtered_countries = apply_filters( sprintf( 'woodev_shipping_plugin_%s_accepted_countries', $this->get_id_underscored() ), $this->countries, $this );

			return is_array( $filtered_countries ) ? $filtered_countries : $this->countries;
		}
	}

endif;
