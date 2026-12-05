<?php
/**
 * The «Pickup point» block of an order e-mail (HTML).
 *
 * Override in a theme: {theme}/woocommerce/woodev/shipping/emails/pickup-point.php
 *
 * @since 2.1.41
 *
 * @package Woodev\Framework\Shipping
 * @var WC_Order $order
 * @var bool     $sent_to_admin
 * @var string   $point_name    the point's name, may be empty.
 * @var string   $point_address the point's address.
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="woodev-pickup-point" style="margin-bottom: 40px;">
	<h2><?php echo esc_html__( 'Pickup point', 'woodev-plugin-framework' ); ?></h2>
	<p>
		<?php if ( '' !== $point_name ) : ?>
			<strong><?php echo esc_html( $point_name ); ?></strong><br>
		<?php endif; ?>
		<?php echo esc_html( $point_address ); ?>
	</p>
</div>
