<?php
/**
 * Account-local catalogue files and fetch logs.
 *
 * @package Woodev\Framework\Marketplace\Feed
 */

namespace Woodev\Framework\Marketplace\Feed;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps private staging and published files on the same filesystem.
 *
 * @since 2.1.56
 */
final class Feed_Files {

	private const FETCH_LIMIT = 25;

	private string $directory;

	/**
	 * Points to a private per-account directory.
	 *
	 * @since 2.1.56
	 *
	 * @param string $directory The private filesystem path.
	 */
	public function __construct( string $directory ) {
		$this->directory = $directory;
	}

	/**
	 * Serializes a submission or an assembly step. Serving opens the published file independently.
	 *
	 * @since 2.1.56
	 *
	 * @template T
	 * @param callable():T $work Submission or assembly step.
	 * @return T
	 */
	public function with_build_lock( callable $work ) {
		return $this->locked( 'build.lock', $work );
	}

	/**
	 * Returns the path of a file in this account's private directory.
	 *
	 * @since 2.1.56
	 *
	 * @param string $name Internal filename.
	 * @return string
	 */
	public function path( string $name ): string {
		return $this->directory . '/' . $name;
	}

	/**
	 * Returns the last build time, current error and the most recent fetches.
	 *
	 * @since 2.1.56
	 *
	 * @return array{built_at:int,error:string,fetches:array<int,array<string,mixed>>}
	 */
	public function status(): array {
		$published = $this->path( 'published' );
		clearstatcache( true, $published );

		return [
			'built_at' => is_file( $published ) ? (int) filemtime( $published ) : 0,
			'error'    => (string) ( $this->read( 'build.json' )['error'] ?? '' ),
			'fetches'  => $this->read( 'fetches.json' ),
		];
	}

	/**
	 * Records a completed HTTP request. This lock is independent of assembly.
	 *
	 * @since 2.1.56
	 *
	 * @param string $agent  HTTP user agent.
	 * @param int    $status HTTP answer.
	 * @param int    $bytes  Bytes transferred.
	 * @return void
	 */
	public function record_fetch( string $agent, int $status, int $bytes ): void {
		$this->locked(
			'fetches.lock',
			function () use ( $agent, $status, $bytes ): void {
				$fetches   = $this->read( 'fetches.json' );
				$fetches[] = [
					'time'  => time(),
					'agent' => substr( $agent, 0, 512 ),
					'code'  => $status,
					'bytes' => $bytes,
				];

				$this->write( 'fetches.json', array_slice( $fetches, -self::FETCH_LIMIT ) );
			}
		);
	}

	/**
	 * Reads an atomically replaced state file.
	 *
	 * @since 2.1.56
	 *
	 * @param string $name Internal filename.
	 * @return array<mixed>
	 */
	public function read( string $name ): array {
		$path = $this->path( $name );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- A file before the first write is normal.
		$data = @file_get_contents( $path );
		if ( false === $data ) {
			if ( is_file( $path ) ) {
				throw new \RuntimeException( 'Cannot read the catalogue file state.' );
			}

			return [];
		}

		$decoded = json_decode( $data, true, 512, JSON_THROW_ON_ERROR );
		if ( ! is_array( $decoded ) ) {
			throw new \RuntimeException( 'Invalid catalogue file state.' );
		}

		return $decoded;
	}

	/**
	 * Atomically saves build or fetch state under its corresponding lock.
	 *
	 * @since 2.1.56
	 *
	 * @param string       $name Internal filename.
	 * @param array<mixed> $data State.
	 * @return void
	 */
	public function write( string $name, array $data ): void {
		$path = $this->path( $name );
		$temp = $path . '.tmp';
		$json = wp_json_encode( $data, JSON_INVALID_UTF8_SUBSTITUTE );

		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- Local filesystem with explicit error checks. Warnings must stay out of the public response.
		if ( false === $json || @file_put_contents( $temp, $json ) !== strlen( $json ) || ! @rename( $temp, $path ) ) {
			throw new \RuntimeException( 'Cannot save the catalogue file state.' );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * Executes a callback with an exclusive filesystem lock.
	 *
	 * @template T
	 * @param string       $name Internal lock filename.
	 * @param callable():T $work Callback.
	 * @return T
	 */
	private function locked( string $name, callable $work ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- Direct local access is required for locks. Failures are handled here.
		if ( ( ! is_dir( $this->directory ) && ! @mkdir( $this->directory, 0700, true ) && ! is_dir( $this->directory ) ) || is_link( $this->directory ) ) {
			throw new \RuntimeException( 'Cannot create the private catalogue directory.' );
		}

		$lock = @fopen( $this->path( $name ), 'c' );
		if ( false === $lock ) {
			throw new \RuntimeException( 'Cannot open the catalogue file lock.' );
		}

		try {
			if ( ! flock( $lock, LOCK_EX ) ) {
				throw new \RuntimeException( 'Cannot lock the catalogue file.' );
			}

			return $work();
		} finally {
			fclose( $lock );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged
	}
}
