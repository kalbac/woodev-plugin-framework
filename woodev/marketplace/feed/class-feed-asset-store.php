<?php
/**
 * Account-scoped immutable file staging.
 *
 * @package Woodev\Framework\Marketplace\Feed
 */

namespace Woodev\Framework\Marketplace\Feed;

defined( 'ABSPATH' ) || exit;

/**
 * Stages prepared bytes before a snapshot can reference them.
 *
 * @since 2.1.59
 */
final class Feed_Asset_Store {
	private const RESERVATION = 3600;

	private Feed_Files $files;

	private Feed_References $references;

	private int $account_id;

	/** @var callable(string):string */
	private $url;

	/** @var callable():bool */
	private $may_stage;

	/**
	 * @internal
	 * @since 2.1.59
	 * @param Feed_Files              $files      Account's storage.
	 * @param Feed_References         $references Account reference index.
	 * @param int                     $account_id Account id.
	 * @param callable(string):string $url Given an asset id, resolves its scoped URL.
	 * @param callable():bool         $may_stage  Checks live account ownership under the storage lock.
	 */
	public function __construct( Feed_Files $files, Feed_References $references, int $account_id, callable $url, callable $may_stage ) {
		$this->files      = $files;
		$this->references = $references;
		$this->account_id = $account_id;
		$this->url        = $url;
		$this->may_stage  = $may_stage;
	}

	/**
	 * Publishes the writer's completed bytes once and reserves them for snapshot commit.
	 *
	 * @since 2.1.59
	 * @param string                $extension Lowercase output extension, without a dot.
	 * @param callable(string):void $write     Writes a complete nonempty file at the temporary pathname or throws.
	 * @return Feed_Asset
	 */
	public function stage( string $extension, callable $write ): Feed_Asset {
		if ( ! preg_match( '/^[a-z0-9]{1,10}$/D', $extension ) ) {
			throw new \InvalidArgumentException( 'Invalid catalogue asset extension.' );
		}

		$result = $this->files->with_build_lock(
			function () use ( $extension, $write ): Feed_Asset {
				if ( ! ( $this->may_stage )() ) {
					throw new \RuntimeException( 'Cannot stage assets after the catalogue account was disabled or erased.' );
				}
				self::clear_stage( $this->files );
				$temp = $this->files->path( 'asset-stage.' . $extension );
				$this->files->write( 'asset-stage.json', [ 'extension' => $extension ] );
				try {
					$write( $temp );
					clearstatcache( true, $temp );
					if ( is_link( $temp ) || ! is_file( $temp ) || ! filesize( $temp ) ) {
						throw new \InvalidArgumentException( 'The catalogue asset writer must create a nonempty regular file.' );
					}

					$hash = hash_file( 'sha256', $temp );
					if ( false === $hash ) {
						throw new \RuntimeException( 'Cannot hash the prepared catalogue asset.' );
					}

					$id   = $hash . '.' . $extension;
					$path = $this->files->path( 'asset-' . $id );
					if ( is_link( $path ) || ( file_exists( $path ) && ! is_file( $path ) ) ) {
						throw new \RuntimeException( 'Invalid catalogue asset destination.' );
					}

					$this->references->reserve( $this->account_id, 'file', $id, time() + self::RESERVATION );
					// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- The scoped lock makes this a publish-once rename.
					if ( ! is_file( $path ) && ! @rename( $temp, $path ) ) {
						throw new \RuntimeException( 'Cannot publish the prepared catalogue asset.' );
					}
					Feed_Files::share_with_group( $path );
					return new Feed_Asset( $id, ( $this->url )( $id ) );
				} finally {
					self::clear_stage( $this->files );
				}
			}
		);

		if ( null === $result ) {
			throw new \RuntimeException( 'Catalogue storage was retired during asset staging.' );
		}
		return $result;
	}

	/**
	 * Checks the filename contract before touching storage.
	 *
	 * @since 2.1.59
	 * @param string $id Asset id.
	 * @return bool
	 */
	public static function valid_id( string $id ): bool {
		return 1 === preg_match( '/^[a-f0-9]{64}\.[a-z0-9]{1,10}$/D', $id );
	}

	/**
	 * Clears an interrupted write using its recorded temporary pathname.
	 *
	 * @internal
	 * @since 2.1.59
	 * @param Feed_Files $files Locked account storage.
	 * @return void
	 */
	public static function clear_stage( Feed_Files $files ): void {
		$state = $files->read( 'asset-stage.json' );
		if ( [] === $state ) {
			return;
		}
		$extension = (string) ( $state['extension'] ?? '' );
		if ( ! preg_match( '/^[a-z0-9]{1,10}$/D', $extension ) ) {
			throw new \RuntimeException( 'Invalid staged catalogue asset pathname.' );
		}
		self::remove( $files->path( 'asset-stage.' . $extension ) );
		self::remove( $files->path( 'asset-stage.json' ) );
	}

	/**
	 * Removes one known private file and checks that removal succeeded.
	 *
	 * @internal
	 * @since 2.1.59
	 * @param string $path Owned pathname.
	 * @return void
	 */
	public static function remove( string $path ): void {
		clearstatcache( true, $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- Unlink the entry itself, including a symlink, without following it.
		if ( ( is_link( $path ) || file_exists( $path ) ) && ! @unlink( $path ) ) {
			throw new \RuntimeException( 'Cannot remove a stored catalogue asset or generation.' );
		}
	}
}
