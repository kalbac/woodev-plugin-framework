<?php
/**
 * Settings-page action result.
 *
 * @package Woodev\Framework\Settings
 */

namespace Woodev\Framework\Settings;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\\Woodev\\Framework\\Settings\\Settings_Action_Result' ) ) :

	/**
	 * Immutable outcome of one {@see Settings_Action} run. Any plugin returns it from a button's callback, whatever it
	 * sells. {@see \Woodev\Framework\Shipping\Settings\Tool_Result} is its shipping-module name.
	 *
	 * Deliberately NOT {@see \Woodev_Connection_Result}, even though the shapes coincide (`success` + `message`): a
	 * button is an ordinary merchant action, a connection test is a credential handshake, and the two must stay free to
	 * diverge (#505, spec D1).
	 *
	 * Built only via {@see self::success()} / {@see self::failure()}.
	 *
	 * @since 2.1.40
	 */
	class Settings_Action_Result {
		/**
		 * @var bool whether the run succeeded.
		 */
		private bool $success;

		/**
		 * @var string what the merchant reads.
		 */
		private string $message;

		/**
		 * The new options of the field a field action sits beside; null when the run changes none.
		 *
		 * @var array<int,array{value:string,label:string}>|null
		 */
		private ?array $options = null;

		/**
		 * Final, so that `new static` is safe for every subclass.
		 *
		 * @since 2.1.40
		 *
		 * @param bool   $success whether the run succeeded.
		 * @param string $message human-readable message (Russian source).
		 */
		final private function __construct( bool $success, string $message ) {
			$this->success = $success;
			$this->message = $message;
		}

		/**
		 * Builds a successful result of the class it is called on.
		 *
		 * @since 2.1.40
		 *
		 * @param string $message optional message.
		 *
		 * @return static
		 */
		public static function success( string $message = '' ): self {
			return new static( true, $message );
		}

		/**
		 * Builds a failed result of the class it is called on.
		 *
		 * @since 2.1.40
		 *
		 * @param string $message failure message.
		 *
		 * @return static
		 */
		public static function failure( string $message ): self {
			return new static( false, $message );
		}

		/**
		 * A copy of this result carrying new options for the field the button sits beside
		 * ({@see Settings_Section::with_field_actions()}). The settings page puts them into the field's list at once,
		 * without a reload; the field's value and every unsaved edit stay as they were. The list replaces the old one,
		 * so it must be complete. The page applies it from a successful run only, and ignores it for a button that does
		 * not sit beside a field.
		 *
		 * The settings handler must offer the same options on the next request, or saving a newly listed value is refused.
		 *
		 * @since 2.1.40
		 *
		 * @param array<int|string,mixed> $options an ordered list of `[ 'value' => …, 'label' => … ]` pairs, or a value => label map.
		 *
		 * @return static
		 */
		public function with_options( array $options ): self {
			$pairs = self::to_option_pairs( $options );

			if ( null === $pairs ) {
				_doing_it_wrong( __METHOD__, 'Every option needs a scalar value and a string label; the options were ignored.', '2.1.38' );

				return $this;
			}

			$copy          = clone $this;
			$copy->options = $pairs;

			return $copy;
		}

		/**
		 * Normalizes either accepted shape into an ordered list of pairs, which keeps numeric values in their declared order
		 * through JSON.
		 *
		 * @param array<int|string,mixed> $options pairs or a value => label map.
		 *
		 * @return array<int,array{value:string,label:string}>|null null when an entry is malformed.
		 */
		private static function to_option_pairs( array $options ): ?array {
			$pairs = [];

			foreach ( $options as $key => $option ) {
				$is_pair = is_array( $option );
				$value   = $is_pair ? ( $option['value'] ?? null ) : $key;
				$label   = $is_pair ? ( $option['label'] ?? null ) : $option;

				if ( ! is_scalar( $value ) || ! is_string( $label ) ) {
					return null;
				}

				$pairs[] = [
					'value' => (string) $value,
					'label' => $label,
				];
			}

			return $pairs;
		}

		/**
		 * @since 2.1.40
		 * @return array<int,array{value:string,label:string}>|null the field's new options, or null when the run changes none.
		 */
		public function get_options(): ?array {
			return $this->options;
		}

		/**
		 * @since 2.1.40
		 * @return bool
		 */
		public function is_success(): bool {
			return $this->success;
		}

		/**
		 * @since 2.1.40
		 * @return string
		 */
		public function get_message(): string {
			return $this->message;
		}

		/**
		 * REST payload shape. `options` is present only on a result built {@see self::with_options()}.
		 *
		 * @since 2.1.40
		 * @return array{success:bool,message:string,options?:array<int,array{value:string,label:string}>}
		 */
		public function to_array(): array {
			$data = [
				'success' => $this->success,
				'message' => $this->message,
			];

			if ( null !== $this->options ) {
				$data['options'] = $this->options;
			}

			return $data;
		}
	}

endif;
