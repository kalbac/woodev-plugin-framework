<?php
/**
 * WooCommerce stand-ins for {@see \Woodev\Tests\Unit\Shipping\RateFailureRecoveryTest}. Required only from its
 * separate processes: classes declared in the shared PHPUnit process cannot be undeclared.
 *
 * @package Woodev\Tests\Unit
 */

namespace {

	if ( ! class_exists( 'WC_Shipping_Method', false ) ) {
		class WC_Shipping_Method {}
	}

	if ( ! class_exists( 'WC_Cart', false ) ) {
		class WC_Cart {

			/** @var bool */
			public bool $empty = false;

			/** @var int how many times the totals were calculated */
			public int $calculations = 0;

			/** @var callable|null what a calculation does to the session */
			public $on_calculate = null;

			/** @var array<int, array<string, mixed>> the packages the cart would be shipped in */
			public array $shipping_packages = [];

			public function get_shipping_packages(): array {
				return $this->shipping_packages;
			}

			public function is_empty(): bool {
				return $this->empty;
			}

			public function calculate_totals(): void {
				++$this->calculations;

				if ( null !== $this->on_calculate ) {
					( $this->on_calculate )();
				}
			}
		}
	}

	/**
	 * The bootstrap's `WP_REST_Request` stand-in has no method or route accessor.
	 */
	class Woodev_Rate_Failure_Request extends WP_REST_Request {

		/** @var string */
		private string $verb;

		/** @var string */
		private string $route;

		public function __construct( string $verb, string $route ) {
			parent::__construct();
			$this->verb  = $verb;
			$this->route = $route;
		}

		public function get_method(): string {
			return $this->verb;
		}

		public function get_route(): string {
			return $this->route;
		}
	}

	class Woodev_Rate_Failure_Method extends WC_Shipping_Method {

		/** @var string */
		private string $rate_id;

		public function __construct( string $rate_id ) {
			$this->rate_id = $rate_id;
		}

		public function get_rate_id(): string {
			return $this->rate_id;
		}
	}
}

namespace Automattic\WooCommerce\StoreApi\Exceptions {

	if ( ! class_exists( RouteException::class, false ) ) {
		class RouteException extends \Exception {

			/** @var string */
			public $error_code;

			public function __construct( $error_code, $message, $http_status_code = 400 ) {
				$this->error_code = $error_code;

				parent::__construct( $message, $http_status_code );
			}
		}
	}
}
