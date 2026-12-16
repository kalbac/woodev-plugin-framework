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

	/** @var array<string,true> Account locks already held by this request. */
	private static array $building = [];

	private string $root;

	private string $directory;

	/** @var callable():bool */
	private $active;

	/**
	 * Points to a private per-account directory.
	 *
	 * @since 2.1.56
	 *
	 * @param string          $root      Plugin storage root.
	 * @param string          $directory Private account directory.
	 * @param callable():bool $active    Whether this account still has its token.
	 */
	public function __construct( string $root, string $directory, callable $active ) {
		$this->root      = $root;
		$this->directory = $directory;
		$this->active    = $active;
	}

	/**
	 * Serializes a submission or an assembly step. Serving opens the published file independently.
	 *
	 * @since 2.1.56
	 *
	 * @template T
	 * @param callable():T $work Submission or assembly step.
	 * @return T|null Null when this account was removed while waiting.
	 */
	public function with_build_lock( callable $work ) {
		if ( isset( self::$building[ $this->directory ] ) ) {
			return $work();
		}
		return $this->with_account_lock(
			'build.lock',
			function () use ( $work ) {
				self::$building[ $this->directory ] = true;
				try {
					return $work();
				} finally {
					unset( self::$building[ $this->directory ] );
				}
			}
		);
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
	 * Reads the single commit point for the XML and its manifests.
	 *
	 * @internal
	 * @since 2.1.59
	 * @return array{generation?:string,retired?:bool,exposure?:bool,bytes?:int,active_count?:int}
	 */
	public function publication(): array {
		$pointer = $this->read( 'published.json' );
		if ( [] !== $pointer && ( ! is_string( $pointer['generation'] ?? null ) || ! preg_match( '/^[a-f0-9]{32}$/D', $pointer['generation'] ) ) ) {
			throw new \RuntimeException( 'Invalid catalogue generation pointer.' );
		}
		return $pointer;
	}

	/**
	 * Resolves the served XML, including the legacy file before the first tracked publication.
	 *
	 * @internal
	 * @since 2.1.59
	 * @param array{generation?:string,retired?:bool,exposure?:bool,bytes?:int,active_count?:int}|null $pointer Publication already read under the reader lock.
	 * @return string|null
	 */
	public function published_path( ?array $pointer = null ): ?string {
		$pointer = $pointer ?? $this->publication();
		if ( ! isset( $pointer['generation'] ) ) {
			return $this->path( 'published' );
		}
		return ! empty( $pointer['retired'] ) ? null : $this->path( 'xml-' . $pointer['generation'] );
	}

	/**
	 * Reads the active count of the actual served file under the build lock.
	 *
	 * @internal
	 * @since 2.1.61
	 * @return int|null Null for pre-count publications or when no file has been published.
	 */
	public function published_active_count(): ?int {
		$pointer = $this->publication();
		if ( isset( $pointer['generation'] ) ) {
			return $pointer['active_count'] ?? null;
		}

		$inode = $this->xml_inode( 'published' );
		return $this->read( 'legacy-counts.json' )[ $inode ] ?? null;
	}

	/**
	 * Records the incoming legacy XML count before its atomic rename.
	 *
	 * @internal
	 * @since 2.1.61
	 * @param int $inode        Draft XML inode.
	 * @param int $active_count Active rows in the draft.
	 * @return void
	 */
	public function record_legacy_count( int $inode, int $active_count ): void {
		// If the rename fails, the previous XML still resolves to its own count.
		$previous = $this->xml_inode( 'published' );
		$counts = $this->read( 'legacy-counts.json' );
		$keep = isset( $counts[ $previous ] ) ? [ $previous => $counts[ $previous ] ] : [];
		$keep[ $inode ] = $active_count;
		$this->write( 'legacy-counts.json', $keep );
	}

	/**
	 * Identifies a legacy XML file across its local rename.
	 *
	 * @internal
	 * @since 2.1.61
	 * @param string $name Internal XML file name.
	 * @return int Zero if missing.
	 */
	public function xml_inode( string $name ): int {
		$path = $this->path( $name );
		clearstatcache( true, $path );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Missing XML is a normal publication state.
		return (int) @fileinode( $path );
	}

	/**
	 * Pins the account while HTTP streams an open file. The caller closes the lock handle after streaming.
	 *
	 * @internal
	 * @since 2.1.59
	 * @return resource|null
	 */
	public function pin_reader() {
		if ( ! is_dir( $this->directory ) || ! ( $this->active )() ) {
			return null;
		}
		$pin = self::open_lock( $this->directory, 'readers.lock', LOCK_SH, false );
		if ( null !== $pin && ! ( $this->active )() ) {
			fclose( $pin ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Release the reader barrier.
			return null;
		}
		return $pin;
	}

	/**
	 * Waits for readers before switching or collecting a generation under the build lock.
	 *
	 * @internal
	 * @since 2.1.59
	 * @template T
	 * @param callable():T $work Work to run.
	 * @return T|null
	 */
	public function without_readers( callable $work ) {
		return self::locked( $this->directory, 'readers.lock', LOCK_EX, $work, false );
	}

	/**
	 * Returns the last build time, current error and the most recent fetches.
	 *
	 * @since 2.1.56
	 *
	 * @return array{built_at:int,error:string,fetches:array<int,array<string,mixed>>,hold:array{candidate_id:string,previous_count:int,candidate_count:int,removed:int}|null}
	 */
	public function status(): array {
		$published = $this->published_path();
		$build = $this->read( 'build.json' );
		clearstatcache();

		return [
			'built_at' => null !== $published && is_file( $published ) ? (int) filemtime( $published ) : 0,
			'error'    => (string) ( $build['error'] ?? '' ),
			'hold'     => $build['hold'] ?? null,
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
		$this->with_account_lock(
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
		if ( false === $json || @file_put_contents( $temp, $json ) !== strlen( $json ) ) {
			throw new \RuntimeException( 'Cannot save the catalogue file state.' );
		}
		self::share_with_group( $temp );
		if ( ! @rename( $temp, $path ) ) {
			throw new \RuntimeException( 'Cannot replace the catalogue file state.' );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * Serializes per-account writes and excludes account removal.
	 *
	 * @template T
	 * @param string       $name Internal account lock filename.
	 * @param callable():T $work Callback.
	 * @return T|null
	 */
	private function with_account_lock( string $name, callable $work ) {
		return self::locked(
			$this->root,
			'storage.lock',
			LOCK_SH,
			function () use ( $name, $work ) {
				if ( ! ( $this->active )() ) {
					return null;
				}

				return self::locked( $this->directory, $name, LOCK_EX, $work );
			},
			false
		);
	}

	/**
	 * Locks a private directory. WordPress inherits the parent directory's permissions.
	 *
	 * @since 2.1.56
	 *
	 * @template T
	 * @param string       $directory Private directory.
	 * @param string       $name      Internal lock filename.
	 * @param int          $mode      Shared or exclusive lock.
	 * @param callable():T $work      Callback.
	 * @param bool         $create    Whether a missing directory can be created.
	 * @return T|null
	 */
	public static function locked( string $directory, string $name, int $mode, callable $work, bool $create = true ) {
		$lock = self::open_lock( $directory, $name, $mode, $create );
		if ( null === $lock ) {
			return null;
		}
		try {
			if ( 'storage.lock' === $name ) {
				self::protect_root( $directory );
			}
			return $work();
		} finally {
			fclose( $lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Release the local file lock.
		}
	}

	/** @return resource|null */
	private static function open_lock( string $directory, string $name, int $mode, bool $create ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- Local filesystem locks require streams.
		if ( ! $create && ! is_dir( $directory ) ) {
			return null;
		}

		if ( is_link( $directory ) || ( $create && ! wp_mkdir_p( $directory ) ) ) {
			throw new \RuntimeException( 'Cannot create the private catalogue directory.' );
		}

		$path = $directory . '/' . $name;
		if ( is_link( $path ) ) {
			throw new \RuntimeException( 'Invalid catalogue lock path.' );
		}
		$lock = @fopen( $path, 'c' );
		if ( false === $lock ) {
			if ( ! $create && ! is_dir( $directory ) ) {
				return null;
			}
			throw new \RuntimeException( 'Cannot open the catalogue file lock.' );
		}

		self::share_with_group( $path );
		if ( ! flock( $lock, $mode ) ) {
			fclose( $lock );
			throw new \RuntimeException( 'Cannot lock the catalogue file.' );
		}
		return $lock;
		// phpcs:enable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * Keeps files writable across CLI and HTTP workers when the operator shares their directory by group.
	 *
	 * @since 2.1.56
	 *
	 * @param string $path File whose directory permissions determine group access.
	 * @return void
	 */
	public static function share_with_group( string $path ): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged
		$directory_mode = @fileperms( dirname( $path ) );
		$file_mode      = @fileperms( $path );

		if ( false !== $directory_mode && false !== $file_mode && ( $directory_mode & 0020 ) && 0060 !== ( $file_mode & 0060 ) ) {
			@chmod( $path, ( $file_mode & 0777 ) | 0060 );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * Adds the usual uploads-directory guards. The opaque path also works on servers that ignore .htaccess.
	 *
	 * @param string $root Private root.
	 * @return void
	 */
	private static function protect_root( string $root ): void {
		foreach ( [
			'index.html' => '',
			'.htaccess' => "Deny from all\n",
		] as $name => $contents ) {
			$path = $root . '/' . $name;
			if ( ! file_exists( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- These guards are supplemental to the random path.
				@file_put_contents( $path, $contents );
			}
		}
	}
}
