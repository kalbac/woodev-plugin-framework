<?php
/**
 * Woodev Tool Result
 *
 * Result of running one «Инструменты» tool (issue #505). The whole shape lives in the neutral
 * {@see \Woodev\Framework\Settings\Settings_Action_Result} (#2215); this class keeps the shipping-module name, which
 * released plugins return and the signatures of {@see Shipping_Tools_Registry} and the marketplace tools declare.
 *
 * @since 2.0.2
 */

namespace Woodev\Framework\Shipping\Settings;

use Woodev\Framework\Settings\Settings_Action_Result;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
} // Exit if accessed directly

if ( ! class_exists( '\\Woodev\\Framework\\Shipping\\Settings\\Tool_Result' ) ) :

	/**
	 * Immutable outcome of one {@see Shipping_Tool} run. Built via {@see self::success()} / {@see self::failure()}.
	 *
	 * @since 2.0.2
	 * @since 2.1.40 Extends {@see Settings_Action_Result}.
	 */
	final class Tool_Result extends Settings_Action_Result {
		/**
		 * The given result under this name, for the methods whose signature declares it. A `Tool_Result` is returned as is.
		 *
		 * @since 2.1.40
		 *
		 * @param Settings_Action_Result $result a result of either name.
		 *
		 * @return self
		 */
		public static function from( Settings_Action_Result $result ): self {
			if ( $result instanceof self ) {
				return $result;
			}

			$copy    = $result->is_success() ? self::success( $result->get_message() ) : self::failure( $result->get_message() );
			$options = $result->get_options();

			return null === $options ? $copy : $copy->with_options( $options );
		}
	}

endif;
