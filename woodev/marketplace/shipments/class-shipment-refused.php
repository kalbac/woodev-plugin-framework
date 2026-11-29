<?php
/**
 * Marketplace domain — a refused shipment action.
 *
 * @package Woodev\Framework\Marketplace\Shipments
 */

namespace Woodev\Framework\Marketplace\Shipments;

defined( 'ABSPATH' ) || exit;

/**
 * Nothing was done with a shipment; the message is the sentence the merchant reads, in Russian. The code is the HTTP status of
 * the answer (0 for the usual 409). An adapter may say 502 when the marketplace refused:
 * {@see \Woodev\Framework\Marketplace\Flows\Shipment_Service} passes such a refusal on as 422, whose body a proxy in front of
 * the shop keeps.
 *
 * @since 2.1.28
 */
final class Shipment_Refused extends \RuntimeException {
}
