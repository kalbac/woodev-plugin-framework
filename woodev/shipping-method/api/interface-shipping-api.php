<?php
/**
 * Woodev Shipping API Interface
 *
 * Defines the contract for shipping provider API implementations.
 * All shipping API classes must implement this interface to ensure
 * consistent communication with shipping carrier services.
 *
 * Note: response/exception types in this interface use the base framework
 * contracts (Woodev_API_Response, Woodev_API_Exception) instead of
 * shipping-specific subclasses. Carrier-specific response objects must
 * implement Woodev_API_Response. The previous draft referenced fictional
 * Woodev_Shipping_API_*_Response / Woodev_Exportable_Order /
 * Woodev_Shipping_Exception classes that were never ported into the
 * framework, making the contract unimplementable. See
 * docs-internal/gotchas/shipping-api-broken-contract.md.
 *
 * @since 1.5.0
 */

namespace Woodev\Framework\Shipping\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
} // Exit if accessed directly

if ( ! interface_exists( '\\Woodev\\Framework\\Shipping\\Api\\Shipping_API' ) ) :

	/**
	 * WooCommerce Shipping Method API
	 *
	 * Provides a standardized interface for interacting with shipping carrier APIs,
	 * including rate calculation, order management, tracking, and pickup point retrieval.
	 *
	 * ⚠ The error contract (#819): the implementation decides what counts as an error, and says
	 * so by THROWING. A method that returns has succeeded — the framework reads no HTTP status
	 * and no error field out of the answer, and {@see \Woodev_API_Base} by itself throws only
	 * when the transport failed: an HTTP 4xx or an error inside a 2xx is returned like any other
	 * answer until the implementation refuses it. So:
	 *
	 * - a refusal MUST throw {@see \Woodev_API_Exception}, whatever shape it arrives in (an HTTP
	 *   4xx, errors in a 2xx body, a verdict read by a follow-up call);
	 * - its message is written for the merchant: a ready sentence in their language that says
	 *   what the carrier refused, not a fixed technical string or a raw body. A refusal's sentence
	 *   is shown after a single-order action and the wizard's export, and goes into the private
	 *   order note of a background export or cancellation. A bulk action on the orders page shows
	 *   only counts: the sentence is in the REST answer's `failures`, which the page does not draw;
	 * - a failure that leaves the outcome unknown MUST stay distinguishable from a refusal. A
	 *   plain exception thrown from a response validation hook is re-typed by the API base by the
	 *   HTTP status; a plain one thrown elsewhere is a refusal. A subclass of your own is never
	 *   re-typed, and the shipment handler reads it as «unknown» only when its code is a 5xx
	 *   (500–599). Where the answer was lost or throttled, throw
	 *   {@see \Woodev_API_Transport_Exception} or {@see \Woodev_API_Rate_Limit_Exception}.
	 *
	 * What a missed refusal costs: from {@see self::cancel_order()} the shipment counts as
	 * cancelled and its carrier id is cleared; from {@see self::create_order()} the missing id
	 * reads as «outcome unknown» and the carrier's reason is lost.
	 *
	 * @since 1.5.0
	 * @since 2.1.39 The error contract is stated (#819).
	 */
	interface Shipping_API {
		/**
		 * Calculates shipping rates for the given parameters.
		 *
		 * Sends a rate calculation request to the shipping carrier API and returns
		 * available shipping options with costs and delivery times.
		 *
		 * @since 1.5.0
		 *
		 * @param array $params {
		 *     Rate calculation parameters.
		 *
		 *     @type string $origin      Origin address or postal code.
		 *     @type string $destination  Destination address or postal code.
		 *     @type array  $packages     Package dimensions and weights.
		 *     @type string $currency     Currency code for rate amounts.
		 * }
		 *
		 * @return \Woodev_API_Response rate calculation response
		 * @throws \Woodev_API_Exception on network timeouts, API errors, or invalid parameters
		 */
		public function calculate_rates( array $params ): \Woodev_API_Response;

		/**
		 * Retrieves available pickup points for the given parameters.
		 *
		 * Queries the shipping carrier API for pickup point locations based on
		 * the provided search criteria such as city, postal code, or coordinates.
		 *
		 * @since 1.5.0
		 *
		 * @param array $params {
		 *     Pickup point search parameters.
		 *
		 *     @type string $city        City name to search in.
		 *     @type string $postal_code Postal code to search near.
		 *     @type float  $latitude    Latitude for coordinate-based search.
		 *     @type float  $longitude   Longitude for coordinate-based search.
		 *     @type int    $limit       Maximum number of results to return.
		 * }
		 *
		 * @return \Woodev_API_Response pickup points response
		 * @throws \Woodev_API_Exception on network timeouts, API errors, or invalid parameters
		 */
		public function get_pickup_points( array $params ): \Woodev_API_Response;

		/**
		 * Creates a shipping order with the carrier.
		 *
		 * Submits the order to the shipping carrier API for fulfillment,
		 * returning an order identifier and tracking number if available.
		 *
		 * @since 1.5.0
		 *
		 * @param \WC_Order $order the order to export to the shipping carrier
		 *
		 * @return \Woodev_API_Response order creation response, carrying the carrier's order id
		 * @throws \Woodev_API_Exception on network timeouts, and for every refusal, with the sentence
		 *                              for the merchant as its message — see the error contract above
		 */
		public function create_order( \WC_Order $order ): \Woodev_API_Response;

		/**
		 * Retrieves the current status of a shipping order.
		 *
		 * Queries the carrier API for the latest information about an existing order,
		 * including its status and tracking number.
		 *
		 * @since 1.5.0
		 *
		 * @param string $order_id the carrier-assigned order identifier
		 *
		 * @return \Woodev_API_Response order status response
		 * @throws \Woodev_API_Exception on network timeouts, API errors, or if the order is not found
		 */
		public function get_order( string $order_id ): \Woodev_API_Response;

		/**
		 * Cancels a shipping order with the carrier.
		 *
		 * Sends a cancellation request to the carrier API. Returning means the carrier
		 * cancelled the order: the framework does not inspect the response.
		 *
		 * @since 1.5.0
		 *
		 * @param string $order_id the carrier-assigned order identifier
		 *
		 * @return \Woodev_API_Response order cancellation response
		 * @throws \Woodev_API_Exception on network timeouts, and whenever the carrier did not cancel, with
		 *                              the sentence for the merchant as its message
		 */
		public function cancel_order( string $order_id ): \Woodev_API_Response;

		/**
		 * Retrieves tracking information for a shipment.
		 *
		 * Queries the carrier API for the full tracking history and current
		 * delivery status of a shipment by its tracking number.
		 *
		 * @since 1.5.0
		 *
		 * @param string $tracking_number the carrier-assigned tracking number
		 *
		 * @return \Woodev_API_Response tracking information response
		 * @throws \Woodev_API_Exception on network timeouts, API errors, or if the tracking number is not found
		 */
		public function get_tracking( string $tracking_number ): \Woodev_API_Response;

		/**
		 * Returns the most recent request object.
		 *
		 * @since 1.5.0
		 *
		 * @return \Woodev_API_Request the most recent request object
		 */
		public function get_request(): \Woodev_API_Request;

		/**
		 * Returns the most recent response object, or null before any request has run
		 * or after one failed before producing a parsed response.
		 *
		 * @since 1.5.0
		 *
		 * @return \Woodev_API_Response|null the most recent response, or null when none
		 */
		public function get_response(): ?\Woodev_API_Response;
	}

endif;
