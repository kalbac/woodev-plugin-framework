<?php
/**
 * Holding an access check to its bounds at the HTTP boundary.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Jobs;

use Woodev\Framework\Marketplace\Account\Part_Request;
use Woodev\Framework\Marketplace\Account\Part_Request_Spent;

defined( 'ABSPATH' ) || exit;

/**
 * While the question runs, every request of the WordPress HTTP API spends one of the {@see Part_Request}'s requests, gets no
 * longer a timeout than the time left and follows no redirect on its own (a followed one would not be counted). A request the
 * bounds do not allow is not sent: it answers with a `WP_Error`.
 *
 * The refusal is made in two steps, because an exception thrown out of a filter would leave WordPress's hook stack unwound:
 * `http_request_args` counts and marks, `pre_http_request` answers a marked request.
 *
 * @since 2.1.38
 */
final class Part_Request_Guard {
	private const REFUSED = 'woodev_part_request_refused';

	/**
	 * Runs a question within the bounds.
	 *
	 * @since 2.1.38
	 *
	 * @param Part_Request $request  Bounds.
	 * @param callable     $question `function (): mixed`.
	 * @return mixed What the question returned.
	 * @throws \Throwable Whatever the question throws.
	 */
	public static function run( Part_Request $request, callable $question ) {
		$count = static function ( $args ) use ( $request ) {
			return self::counted( $request, (array) $args );
		};
		$block = static function ( $response, $args ) {
			return isset( $args[ self::REFUSED ] ) ? new \WP_Error( self::REFUSED, $args[ self::REFUSED ] ) : $response;
		};

		add_filter( 'http_request_args', $count, PHP_INT_MAX );
		add_filter( 'pre_http_request', $block, PHP_INT_MAX, 2 );

		try {
			return call_user_func( $question );
		} finally {
			remove_filter( 'http_request_args', $count, PHP_INT_MAX );
			remove_filter( 'pre_http_request', $block, PHP_INT_MAX );
		}
	}

	/**
	 * Spends one request and bounds its arguments, or marks it as refused.
	 *
	 * @param Part_Request        $request Bounds.
	 * @param array<string,mixed> $args    Request arguments.
	 * @return array<string,mixed>
	 */
	private static function counted( Part_Request $request, array $args ): array {
		try {
			$seconds = $request->take();
		} catch ( Part_Request_Spent $spent ) {
			$args[ self::REFUSED ] = $spent->getMessage();
			return $args;
		}

		$args['timeout']     = min( (float) ( $args['timeout'] ?? $seconds ), $seconds );
		$args['redirection'] = 0;

		return $args;
	}
}
