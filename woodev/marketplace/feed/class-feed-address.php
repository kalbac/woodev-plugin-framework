<?php
/**
 * Public per-account catalogue download.
 *
 * @package Woodev\Framework\Marketplace\Feed
 */

namespace Woodev\Framework\Marketplace\Feed;

use Woodev\Framework\Marketplace\Data\Wpdb_Account_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Opens an immutable file handle before sending headers and streams the exact bytes.
 *
 * @since 2.1.56
 */
final class Feed_Address {
	private string $namespace;

	private string $scope;

	private Wpdb_Account_Store $accounts;

	private string $media_type;

	/** @var callable(int):Feed_Files */
	private $files;

	/** @var callable */
	private $log_error;

	private ?\WP_REST_Response $response = null;

	/** @var resource|null */
	private $stream;

	/**
	 * Creates the adapter's route.
	 *
	 * @since 2.1.56
	 *
	 * @param string                   $plugin_id Job group (unique to the plugin).
	 * @param string                   $scope     Site and adapter scope.
	 * @param Wpdb_Account_Store       $accounts  Accounts.
	 * @param Feed_Document            $document  Document format.
	 * @param callable(int):Feed_Files $files     Resolves account storage.
	 * @param callable                 $log_error Plugin error logger.
	 */
	public function __construct( string $plugin_id, string $scope, Wpdb_Account_Store $accounts, Feed_Document $document, callable $files, callable $log_error ) {
		$this->namespace = $plugin_id . '/v1';
		$this->scope     = $scope;
		$this->accounts  = $accounts;
		$this->files     = $files;
		$this->log_error = $log_error;
		$media_type      = $document->feed_content_type();
		$this->media_type = preg_match( '~^[a-z0-9][a-z0-9.+-]*/[a-z0-9][a-z0-9.+-]*$~iD', $media_type ) ? $media_type : 'application/octet-stream';
	}

	/**
	 * Registers the public download and its raw response handler.
	 *
	 * @since 2.1.56
	 *
	 * @return void
	 */
	public function register(): void {
		add_action(
			'rest_api_init',
			function (): void {
				register_rest_route(
					$this->namespace,
					'/catalogue/(?P<account>[1-9][0-9]*)/(?P<token>[a-f0-9]{64})',
					[
						'methods'             => [ 'GET', 'HEAD' ],
						'permission_callback' => '__return_true',
						'callback'            => [ $this, 'download' ],
					]
				);
			}
		);
		add_filter( 'rest_pre_serve_request', [ $this, 'serve' ], 10, 4 );
	}

	/**
	 * Returns the shareable address for this account.
	 *
	 * @since 2.1.56
	 *
	 * @param int $account_id Account id.
	 * @return string
	 */
	public function url( int $account_id ): string {
		return rest_url( $this->namespace . '/catalogue/' . $account_id . '/' . $this->token( $account_id ) );
	}

	/**
	 * Authenticates the URL and obtains a handle to the currently published file.
	 *
	 * @since 2.1.56
	 *
	 * @param \WP_REST_Request $request Incoming request.
	 * @return \WP_REST_Response
	 */
	public function download( \WP_REST_Request $request ): \WP_REST_Response {
		$account_id = (int) $request['account'];
		$response   = new \WP_REST_Response(
			null,
			404,
			[
				'Cache-Control' => 'no-store',
				'X-Content-Type-Options' => 'nosniff',
				'Content-Security-Policy' => 'sandbox',
			]
		);

		if ( (string) $account_id !== $request['account'] || ! hash_equals( $this->token( $account_id ), (string) $request['token'] ) || null === $this->accounts->get( $account_id ) ) {
			return $response;
		}

		$files = ( $this->files )( $account_id );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- A valid address before first publication has no file.
		$stream = @fopen( $files->path( 'published' ), 'rb' );
		$stat   = false === $stream ? false : fstat( $stream );

		if ( false !== $stat && $stat['size'] > 0 ) {
			$response->set_status( 200 );
			$response->header( 'Content-Type', $this->media_type );
			$response->header( 'Content-Length', (string) $stat['size'] );
		}

		$this->response = $response;
		$this->stream   = false === $stream ? null : $stream;

		return $response;
	}

	/**
	 * Streams successful GETs and logs valid-address requests.
	 *
	 * @since 2.1.56
	 *
	 * @param bool              $served   Whether another handler served the response.
	 * @param \WP_REST_Response $response Response being served.
	 * @param \WP_REST_Request  $request  Incoming request.
	 * @param \WP_REST_Server   $server   REST server.
	 * @return bool
	 */
	public function serve( bool $served, \WP_REST_Response $response, \WP_REST_Request $request, \WP_REST_Server $server ): bool {
		if ( $this->response !== $response ) {
			return $served;
		}

		$status = $response->get_status();
		$bytes  = 0;
		try {
			if ( ! $served && 200 === $status && 'HEAD' !== $request->get_method() && is_resource( $this->stream ) ) {
				// Let PHP finalize the fetch log even if the client drops the connection during streaming.
				$abort = ignore_user_abort( true );
				try {
					$sent  = fpassthru( $this->stream );
					$bytes = false === $sent ? 0 : $sent;
					$this->log_fetch( $request, $status, $bytes );
				} finally {
					ignore_user_abort( (bool) $abort );
				}

				return true;
			}

			$this->log_fetch( $request, $status, $bytes );
			return $served || 200 === $status;
		} finally {
			if ( is_resource( $this->stream ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the binary stream opened at dispatch.
				fclose( $this->stream );
			}
			$this->stream   = null;
			$this->response = null;
		}
	}

	/**
	 * Records the observed response without exposing storage failures.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param int              $status  HTTP answer.
	 * @param int              $bytes   Bytes passed to the HTTP output stream.
	 * @return void
	 */
	private function log_fetch( \WP_REST_Request $request, int $status, int $bytes ): void {
		try {
			( $this->files )( (int) $request['account'] )->record_fetch( (string) $request->get_header( 'user-agent' ), $status, $bytes );
		} catch ( \Throwable $error ) {
			( $this->log_error )( $error->getMessage() );
		}
	}

	/**
	 * Derives an opaque address token from this site's secret and the account.
	 *
	 * @param int $account_id Account id.
	 * @return string
	 */
	private function token( int $account_id ): string {
		return hash_hmac( 'sha256', 'feed-address:' . $this->scope . ':' . $account_id, wp_salt( 'auth' ) );
	}
}
