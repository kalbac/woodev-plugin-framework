<?php
/**
 * The «Pickup point» block of an order e-mail (plain text).
 *
 * Override in a theme: {theme}/woocommerce/woodev/shipping/emails/plain/pickup-point.php
 *
 * @since 2.1.41
 *
 * @package Woodev\Framework\Shipping
 * @var string $point_name    the point's name, may be empty.
 * @var string $point_address the point's address.
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- a plain-text e-mail body, stripped of markup.
echo "\n" . wp_strip_all_tags( __( 'Pickup point', 'woodev-plugin-framework' ) ) . "\n";

if ( '' !== $point_name ) {
	echo wp_strip_all_tags( $point_name ) . "\n";
}

echo wp_strip_all_tags( $point_address ) . "\n\n";
