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

	private Feed_Storage $storage;

	private Wpdb_Account_Store $accounts;

	private string $media_type;

	private ?Feed_Files $files = null;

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
	 * @param string             $plugin_id Job group (unique to the plugin).
	 * @param Feed_Storage       $storage   Site and adapter storage.
	 * @param Wpdb_Account_Store $accounts  Accounts.
	 * @param Feed_Document      $document  Document format.
	 * @param callable           $log_error Plugin error logger.
	 */
	public function __construct( string $plugin_id, Feed_Storage $storage, Wpdb_Account_Store $accounts, Feed_Document $document, callable $log_error ) {
		$this->namespace = $plugin_id . '/v1';
		$this->storage   = $storage;
		$this->accounts  = $accounts;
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
	 * @param int    $account_id Account id.
	 * @param string $token      Persisted token.
	 * @return string
	 */
	public function url( int $account_id, string $token ): string {
		return rest_url( $this->namespace . '/catalogue/' . $account_id . '/' . $token );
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

		if ( (string) $account_id !== $request['account'] ) {
			return $response;
		}

		$token = $this->storage->token( $account_id );
		if ( null === $token || ! hash_equals( $token, (string) $request['token'] ) || null === $this->accounts->get( $account_id ) ) {
			return $response;
		}

		$files = $this->storage->files( $account_id );
		if ( null === $files ) {
			return $response;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- A valid address before first publication has no file.
		$stream = @fopen( $files->path( 'published' ), 'rb' );
		$stat   = false === $stream ? false : fstat( $stream );

		if ( false !== $stat && $stat['size'] > 0 ) {
			$response->set_status( 200 );
			$response->header( 'Content-Type', $this->media_type );
			$response->header( 'Content-Length', (string) $stat['size'] );
		}

		$this->response = $response;
		$this->files    = $files;
		$this->stream   = false === $stream ? null : $stream;

		return $response;
	}

	/**
	 * Streams successful GETs and logs valid-address requests.
	 *
	 * @since 2.1.56
	 *
	 * @param mixed            $served   Value returned by earlier global filters.
	 * @param mixed            $response Response being served.
	 * @param \WP_REST_Request $request  Incoming request.
	 * @param \WP_REST_Server  $server   REST server.
	 * @return mixed The previous filter value for any unrelated response.
	 */
	public function serve( $served, $response, \WP_REST_Request $request, \WP_REST_Server $server ) {
		if ( null === $this->response || $this->response !== $response ) {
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
			$this->files    = null;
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
			if ( null !== $this->files ) {
				$this->files->record_fetch( (string) $request->get_header( 'user-agent' ), $status, $bytes );
			}
		} catch ( \Throwable $error ) {
			( $this->log_error )( $error->getMessage() );
		}
	}
}
