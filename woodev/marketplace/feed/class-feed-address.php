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

	private bool $assets;

	/** @var resource|null */
	private $reader;

	private ?Feed_Files $files = null;

	/** @var callable */
	private $log_error;

	private ?\WP_REST_Response $response = null;

	private ?Feed_References $exposure;

	/** @var array{int,string,int}|null Account, generation and bytes bound to the open XML. */
	private ?array $opened_xml = null;

	/** @var resource|null */
	private $stream;

	/**
	 * Creates the adapter's route.
	 *
	 * @since 2.1.56
	 *
	 * @param string               $plugin_id Job group (unique to the plugin).
	 * @param Feed_Storage         $storage   Site and adapter storage.
	 * @param Wpdb_Account_Store   $accounts  Accounts.
	 * @param Feed_Document        $document  Document format.
	 * @param callable             $log_error Plugin error logger.
	 * @param Feed_References|null $exposure Tracking for an opted-in document.
	 */
	public function __construct( string $plugin_id, Feed_Storage $storage, Wpdb_Account_Store $accounts, Feed_Document $document, callable $log_error, ?Feed_References $exposure = null ) {
		$this->namespace = $plugin_id . '/v1';
		$this->storage   = $storage;
		$this->assets    = $document instanceof Feed_Item_Assets;
		$this->exposure  = $exposure;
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
				$path = '/catalogue/(?P<account>[1-9][0-9]*)/(?P<token>[a-f0-9]{64})';
				$route = [
					'methods'             => [ 'GET', 'HEAD' ],
					'permission_callback' => '__return_true',
					'callback'            => [ $this, 'download' ],
				];
				register_rest_route( $this->namespace, $path, $route );
				if ( $this->assets ) {
					register_rest_route( $this->namespace, $path . '/assets/(?P<asset>[a-f0-9]{64}\.[a-z0-9]{1,10})', $route );
				}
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
	 * Returns the scoped URL for an immutable asset.
	 *
	 * @internal
	 * @since 2.1.59
	 * @param int    $account_id Account id.
	 * @param string $token      Account token.
	 * @param string $asset_id   Immutable asset id.
	 * @return string
	 */
	public function asset_url( int $account_id, string $token, string $asset_id ): string {
		return rest_url( $this->namespace . '/catalogue/' . $account_id . '/' . $token . '/assets/' . $asset_id );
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

		$asset = (string) ( $request->get_url_params()['asset'] ?? '' );
		$token = (string) $request['token'];
		$files = null;
		$pointer = [];
		$this->close_stream();
		try {
			if ( '' !== $asset ) {
				$path = $this->assets ? $this->storage->asset_path( $account_id, $token, $asset ) : null;
				if ( null === $path || null === $this->accounts->get( $account_id ) ) {
					return $response;
				}
			} else {
				$issued = $this->storage->token( $account_id );
				if ( null === $issued || ! hash_equals( $issued, $token ) || null === $this->accounts->get( $account_id ) ) {
					return $response;
				}
				$files = $this->storage->files( $account_id );
				if ( null === $files ) {
					return $response;
				}
				$this->reader = $files->pin_reader();
				$path = null;
				if ( null !== $this->reader ) {
					$pointer = $files->publication();
					$path = $files->published_path( $pointer );
				}
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- A valid address can lack a file.
			$this->stream = null === $path || is_link( $path ) ? null : ( @fopen( $path, 'rb' ) ?: null );
			$stat = null === $this->stream ? false : fstat( $this->stream );
			if ( false !== $stat && $stat['size'] > 0 ) {
				$type = '' === $asset ? $this->media_type : (string) wp_check_filetype( $asset )['type'];
				$response->set_status( 200 );
				$response->header( 'Content-Type', '' !== $type ? $type : 'application/octet-stream' );
				$response->header( 'Content-Length', (string) $stat['size'] );
				if ( null !== $this->exposure && ! empty( $pointer['exposure'] ) && isset( $pointer['generation'] )
					&& ( $pointer['bytes'] ?? null ) === $stat['size'] && flock( $this->stream, LOCK_SH | LOCK_NB ) ) {
					$this->opened_xml = [ $account_id, $pointer['generation'], $stat['size'] ];
				}
			} else {
				$this->close_stream();
			}
		} catch ( \Throwable $error ) {
			$this->close_stream();
			( $this->log_error )( $error->getMessage() );
			return $response;
		}

		$this->response = $response;
		$this->files    = $files;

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
		$method = $_SERVER['REQUEST_METHOD'] ?? '';
		$bytes  = 0;
		$abort  = ignore_user_abort( true );
		try {
			if ( ! $served && 200 === $status && 'HEAD' !== $request->get_method() && 'HEAD' !== $method && is_resource( $this->stream ) ) {
				$opened = $this->opened_xml;
				$eligible = null !== $this->exposure && null !== $opened && 'GET' === $method && 'GET' === $request->get_method()
					&& self::clean_output( $opened[2] );

				$sent  = fpassthru( $this->stream );
				$bytes = false === $sent ? 0 : $sent;
				if ( $eligible && $bytes === $opened[2] && self::flush_output() ) {
					$completed_at = time();
					// The open XML inode pins the generation during finalization. Publication can proceed.
					$this->close_reader();
					try {
						$this->exposure->complete_get( $opened[0], $opened[1], $completed_at );
					} catch ( \Throwable $error ) {
						( $this->log_error )( $error->getMessage() );
					}
				}
				return true;
			}

			return $served || 200 === $status;
		} finally {
			$this->close_stream();
			$this->log_fetch( $request, $status, $bytes );
			$this->response = null;
			$this->files    = null;
			ignore_user_abort( (bool) $abort );
		}
	}

	/**
	 * Verifies that the response starts without previous output or opaque user handlers.
	 *
	 * @param int $bytes Published XML length.
	 * @return bool Whether the output path is safe to measure.
	 */
	private static function clean_output( int $bytes ): bool {
		if ( headers_sent() || 200 !== http_response_code() ) {
			return false;
		}

		$lengths = array_values( preg_grep( '/^Content-Length:/i', headers_list() ) ?: [] );
		if ( 1 !== count( $lengths ) || (string) $bytes !== trim( substr( $lengths[0], strlen( 'Content-Length:' ) ) ) ) {
			return false;
		}

		$buffers = ob_get_status( true );
		return [] === $buffers || ( 1 === count( $buffers )
			&& 'default output handler' === $buffers[0]['name']
			&& 0 === $buffers[0]['buffer_used']
			&& 0 !== ( PHP_OUTPUT_HANDLER_FLUSHABLE & $buffers[0]['flags'] ) );
	}

	/**
	 * Drains the verified PHP buffer before asking the SAPI about connection failure.
	 *
	 * @return bool Whether PHP completed output without a detected failure.
	 */
	private static function flush_output(): bool {
		if ( [] !== ob_get_status( true ) && ( ! ob_flush() || 0 !== ob_get_length() ) ) {
			return false;
		}

		flush();
		return CONNECTION_NORMAL === connection_status() && 200 === http_response_code();
	}

	private function close_reader(): void {
		if ( is_resource( $this->reader ) ) {
			fclose( $this->reader ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Release the publication barrier.
		}
		$this->reader = null;
	}

	private function close_stream(): void {
		if ( is_resource( $this->stream ) ) {
			fclose( $this->stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Release the XML stream and its generation lock.
		}
		$this->close_reader();
		$this->stream     = null;
		$this->opened_xml = null;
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
