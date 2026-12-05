<?php
/**
 * Woodev Shipping Tool
 *
 * Descriptor for one entry in the shipping «Инструменты» section (issue #505). The whole shape lives in the neutral
 * {@see \Woodev\Framework\Settings\Settings_Action} (#1671); this class keeps the shipping-module name, which released
 * plugins build and the {@see Shipping_Tools_Registry} filter requires.
 *
 * @since 2.0.2
 */

namespace Woodev\Framework\Shipping\Settings;

use Woodev\Framework\Settings\Settings_Action;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
} // Exit if accessed directly

if ( ! class_exists( '\\Woodev\\Framework\\Shipping\\Settings\\Shipping_Tool' ) ) :

	/**
	 * Immutable descriptor for one registered shipping tool. Built via {@see self::create()}.
	 *
	 * @since 2.0.2
	 * @since 2.1.39 Extends {@see Settings_Action}.
	 */
	final class Shipping_Tool extends Settings_Action {
	}

endif;
