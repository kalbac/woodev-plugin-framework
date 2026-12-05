<?php
/**
 * Settings-page action descriptor.
 *
 * @package Woodev\Framework\Settings
 */

namespace Woodev\Framework\Settings;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\\Woodev\\Framework\\Settings\\Settings_Action' ) ) :

	/**
	 * Immutable descriptor of one button of a settings section: an entry of a tools block
	 * ({@see Settings_Section::create_tools()}), a button under a section's fields ({@see Settings_Section::with_actions()})
	 * or beside one field ({@see Settings_Section::with_field_actions()}). Any plugin builds it, whatever it sells.
	 * {@see \Woodev\Framework\Shipping\Settings\Shipping_Tool} is its shipping-module name.
	 *
	 * The shape mirrors WooCommerce's `woocommerce_debug_tools` key-for-key (#505, spec D1): `name` / `desc` / `button` /
	 * `callback` / `disabled` / `status_text` / `selector`. `selector` alone differs: ours is a STATIC option list —
	 * `description` / `name` / `placeholder` / `options` (`{value,label}[]`) / `default` — and has no `search_action`.
	 *
	 * Built only via {@see self::create()}. Never serialize {@see self::$callback} to the browser —
	 * {@see self::to_array()} deliberately omits it.
	 *
	 * @since 2.1.40
	 */
	class Settings_Action {
		/**
		 * @var string action id.
		 */
		private string $id;

		/**
		 * @var string action title.
		 */
		private string $name;

		/**
		 * @var string what the action does, shown under the title.
		 */
		private string $desc;

		/**
		 * @var string the button's label.
		 */
		private string $button;

		/**
		 * What runs when the button is pressed.
		 *
		 * @var callable(array<string,mixed>):Settings_Action_Result
		 */
		private $callback;

		/**
		 * @var bool whether the control renders but the action is refused.
		 */
		private bool $disabled;

		/**
		 * @var string why the action is disabled, or a live status line.
		 */
		private string $status_text;

		/**
		 * An optional input rendered BEFORE the button. Null when the action takes no input.
		 *
		 * @var array{description?:string,name:string,placeholder?:string,options:array<int,array{value:string,label:string}>,default?:string}|null
		 */
		private ?array $selector;

		/**
		 * Use {@see self::create()} instead. Final, so that `new static` there is safe for every subclass.
		 *
		 * @since 2.1.40
		 */
		final private function __construct(
			string $id,
			string $name,
			string $desc,
			string $button,
			callable $callback,
			bool $disabled,
			string $status_text,
			?array $selector
		) {
			$this->id          = $id;
			$this->name        = $name;
			$this->desc        = $desc;
			$this->button      = $button;
			$this->callback    = $callback;
			$this->disabled    = $disabled;
			$this->status_text = $status_text;
			$this->selector    = $selector;
		}

		/**
		 * Builds an action descriptor of the class it is called on.
		 *
		 * @since 2.1.40
		 *
		 * @param string                                                                                                                              $id           action id, unique within the tab (or the tools registry).
		 * @param string                                                                                                                              $name         action title.
		 * @param string                                                                                                                              $desc         what the action does.
		 * @param string                                                                                                                              $button       the button's label.
		 * @param callable(array<string,mixed>):Settings_Action_Result                                                                                $callback     what runs on click; receives the selector values keyed by selector `name`.
		 * @param bool                                                                                                                                $disabled     whether the control renders but the action is refused.
		 * @param string                                                                                                                              $status_text  why disabled, or a live status line.
		 * @param array{description?:string,name:string,placeholder?:string,options:array<int,array{value:string,label:string}>,default?:string}|null $selector an optional input rendered before the button.
		 *
		 * @return static
		 */
		public static function create(
			string $id,
			string $name,
			string $desc,
			string $button,
			callable $callback,
			bool $disabled = false,
			string $status_text = '',
			?array $selector = null
		): self {
			return new static( $id, $name, $desc, $button, $callback, $disabled, $status_text, $selector );
		}

		/**
		 * @since 2.1.40
		 * @return string
		 */
		public function get_id(): string {
			return $this->id;
		}

		/**
		 * @since 2.1.40
		 * @return callable(array<string,mixed>):Settings_Action_Result
		 */
		public function get_callback(): callable {
			return $this->callback;
		}

		/**
		 * @since 2.1.40
		 * @return bool
		 */
		public function is_disabled(): bool {
			return $this->disabled;
		}

		/**
		 * @since 2.1.40
		 * @return string
		 */
		public function get_status_text(): string {
			return $this->status_text;
		}

		/**
		 * The selector field names this action's callback expects — used to allow-list incoming REST args to exactly what
		 * this action declared.
		 *
		 * @since 2.1.40
		 * @return string[]
		 */
		public function get_selector_names(): array {
			if ( null === $this->selector ) {
				return [];
			}

			return [ $this->selector['name'] ];
		}

		/**
		 * Runs the action, re-checking everything server-side: a disabled action is refused, and only its own declared
		 * selector names reach the callback — a crafted request cannot widen the args. A callback that returns anything
		 * but a {@see Settings_Action_Result} counts as a failure.
		 *
		 * Does NOT catch exceptions the callback throws.
		 *
		 * @since 2.1.40
		 *
		 * @param array<string,mixed> $args selector values keyed by selector name.
		 *
		 * @return Settings_Action_Result
		 */
		public function run( array $args ): Settings_Action_Result {
			if ( $this->disabled ) {
				return $this->refusal();
			}

			$scoped_args = array_intersect_key( $args, array_flip( $this->get_selector_names() ) );
			$result      = call_user_func( $this->callback, $scoped_args );

			return $result instanceof Settings_Action_Result ? $result : $this->invalid_result();
		}

		/**
		 * The answer to a click on a disabled action.
		 */
		private function refusal(): Settings_Action_Result {
			$message = '' !== $this->status_text ? $this->status_text : __( 'Инструмент недоступен.', 'woodev-plugin-framework' );

			return Settings_Action_Result::failure( $message );
		}

		/**
		 * Reports a callback that broke its contract.
		 */
		private function invalid_result(): Settings_Action_Result {
			_doing_it_wrong(
				self::class . '::run',
				sprintf( 'The callback for settings action "%s" did not return a Settings_Action_Result; treated as failure.', $this->id ),
				'2.0.2'
			);

			return Settings_Action_Result::failure( __( 'Внутренняя ошибка сервера.', 'woodev-plugin-framework' ) );
		}

		/**
		 * Descriptor for the client — the callback is NEVER included.
		 *
		 * @since 2.1.40
		 * @return array{id:string,name:string,desc:string,button:string,disabled:bool,status_text:string,selector?:array<string,mixed>}
		 */
		public function to_array(): array {
			$data = [
				'id'          => $this->id,
				'name'        => $this->name,
				'desc'        => $this->desc,
				'button'      => $this->button,
				'disabled'    => $this->disabled,
				'status_text' => $this->status_text,
			];

			if ( null !== $this->selector ) {
				$data['selector'] = $this->selector;
			}

			return $data;
		}
	}

endif;
