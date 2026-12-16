<?php
/**
 * Persistent site and account storage for catalogue files.
 *
 * @package Woodev\Framework\Marketplace\Feed
 */

namespace Woodev\Framework\Marketplace\Feed;

defined( 'ABSPATH' ) || exit;

/**
 * Gives the public token and on-disk namespace independent random keys.
 *
 * @since 2.1.56
 */
final class Feed_Storage {
	private \wpdb $db;

	private string $options;

	/**
	 * Uses the current site's options table and this plugin's option family.
	 *
	 * @since 2.1.56
	 *
	 * @param \wpdb  $db      Database.
	 * @param string $options Plugin option prefix.
	 */
	public function __construct( \wpdb $db, string $options ) {
		$this->db      = $db;
		$this->options = $options;
	}

	/**
	 * Reads or issues an account's public token.
	 *
	 * @since 2.1.56
	 *
	 * @param int  $account_id Account id.
	 * @param bool $create     Issue the token if absent.
	 * @return string|null
	 */
	public function token( int $account_id, bool $create = false ): ?string {
		if ( null !== $this->key( $this->options . 'feed_retired', false ) || null !== $this->key( $this->options . 'feed_retired_' . $account_id, false ) ) {
			return null;
		}
		return $this->key( $this->token_option( $account_id ), $create );
	}

	/**
	 * Resolves the account's private files. Serving and background rebuilds never issue a token.
	 *
	 * @since 2.1.56
	 *
	 * @param int  $account_id    Account id.
	 * @param bool $create        Provision the site key and token if absent.
	 * @param bool $remember_root Persist the directory before first staging assets.
	 * @return Feed_Files|null
	 */
	public function files( int $account_id, bool $create = false, bool $remember_root = false ): ?Feed_Files {
		return $this->resolve_files( $account_id, $create, $remember_root, false );
	}

	/**
	 * Inspects an existing account's files without provisioning or recording a relocated root.
	 *
	 * @internal
	 * @since 2.1.62
	 *
	 * @param int $account_id Account id.
	 * @return Feed_Files|null
	 */
	public function inspect_files( int $account_id ): ?Feed_Files {
		return $this->resolve_files( $account_id, false, false, true );
	}

	/**
	 * Resolves storage, with provisioning and relocation recording controlled by the caller.
	 *
	 * @since 2.1.62
	 *
	 * @param int  $account_id Account id.
	 * @param bool $create     Provision the site key and token if absent.
	 * @param bool $remember_root Persist the directory before first staging assets.
	 * @param bool $read_only     Resolve storage without recording a relocated root.
	 * @return Feed_Files|null
	 */
	private function resolve_files( int $account_id, bool $create, bool $remember_root, bool $read_only ): ?Feed_Files {
		$key   = $this->key( $this->options . 'feed_storage_key', $create );
		$token = $this->token( $account_id, $create );
		if ( null === $key || null === $token ) {
			return null;
		}

		$root = $this->root( $key, ! $read_only );
		$recorded = $create ? $this->stored_root() : null;
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A recorded location may be outside the current host's open_basedir.
		if ( $create && ( ( null !== $recorded && ! @is_dir( $root ) ) || ! wp_mkdir_p( $root ) ) ) {
			throw new \RuntimeException( 'Cannot initialize the private catalogue directory.' );
		}

		if ( $remember_root ) {
			$this->remember_root( $root, $key );
		}

		return new Feed_Files(
			$root,
			self::account_path( $root, $key, $account_id ),
			fn(): bool => $token === $this->token( $account_id )
				&& $key === $this->key( $this->options . 'feed_storage_key', false )
				&& $root === ( $this->stored_root() ?? $root )
		);
	}

	/**
	 * Resolves a generated asset with the issued token while an already-open XML stream can still refer to it.
	 *
	 * @internal
	 * @since 2.1.59
	 * @param int    $account_id Account id.
	 * @param string $token      Presented bearer token.
	 * @param string $asset      Immutable asset id.
	 * @return string|null
	 */
	public function asset_path( int $account_id, string $token, string $asset ): ?string {
		$issued = $this->key( $this->token_option( $account_id ), false );
		if ( null === $issued || ! hash_equals( $issued, $token ) || ! Feed_Asset_Store::valid_id( $asset ) ) {
			return null;
		}

		$key = $this->key( $this->options . 'feed_storage_key', false );
		if ( null === $key ) {
			return null;
		}
		$root      = $this->root( $key );
		$directory = self::account_path( $root, $key, $account_id );
		return is_link( $root ) || is_link( $directory ) ? null : $directory . '/asset-' . $asset;
	}

	/**
	 * Stops new XML downloads before erasure starts, preserving the token for existing readers' assets.
	 *
	 * @internal
	 * @since 2.1.59
	 * @param int $account_id Account id.
	 * @return void
	 */
	public function revoke_account( int $account_id ): void {
		$this->key( $this->options . 'feed_retired_' . $account_id, true );
	}

	/**
	 * Removes one account's files and token under the exclusive storage lock.
	 *
	 * @since 2.1.56
	 *
	 * @param int $account_id Account id.
	 * @return void
	 */
	public function remove_account( int $account_id ): void {
		$key = $this->key( $this->options . 'feed_storage_key', false );
		if ( null === $key ) {
			return;
		}

		$root = $this->root_for_erase( $key );
		Feed_Files::locked(
			$root,
			'storage.lock',
			LOCK_EX,
			function () use ( $root, $key, $account_id ): void {
				$this->revoke_account( $account_id );
				self::remove_retired_directory( self::account_path( $root, $key, $account_id ) );
				delete_option( $this->token_option( $account_id ) );
				if ( null !== $this->key( $this->token_option( $account_id ), false ) ) {
					throw new \RuntimeException( 'Cannot remove the catalogue address token.' );
				}
			}
		);
	}

	/**
	 * Removes the plugin's private directory before uninstall deletes the keys.
	 *
	 * @since 2.1.56
	 *
	 * @return void
	 */
	public function remove_all(): void {
		$key = $this->key( $this->options . 'feed_storage_key', false );
		if ( null === $key ) {
			return;
		}

		$root = $this->root_for_erase( $key );
		if ( is_dir( $root ) ) {
			Feed_Files::locked(
				$root,
				'storage.lock',
				LOCK_EX,
				function () use ( $root, $key ): void {
					$this->key( $this->options . 'feed_retired', true );
					foreach ( new \FilesystemIterator( $root ) as $entry ) {
						if ( ! in_array( $entry->getFilename(), [ 'storage.lock', '.htaccess', 'index.html', self::scope_filename( $key ) ], true ) ) {
							self::remove_retired_directory( $entry->getPathname() );
						}
					}
					delete_option( $this->options . 'feed_storage_key' );
					if ( null !== $this->key( $this->options . 'feed_storage_key', false ) ) {
						throw new \RuntimeException( 'Cannot retire the catalogue storage key.' );
					}
				},
				false
			);
			self::remove_tree( $root );
		}
	}

	/**
	 * Returns the option name of an account's public token.
	 *
	 * @param int $account_id Account id.
	 * @return string
	 */
	private function token_option( int $account_id ): string {
		return $this->options . 'feed_token_' . $account_id;
	}

	/**
	 * Reads the site key or token fresh. The unique option key makes concurrent first requests agree.
	 *
	 * @param string $name   Option name.
	 * @param bool   $create Whether to insert a missing key.
	 * @return string|null
	 */
	private function key( string $name, bool $create ): ?string {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- Fresh reads under the storage lock also see concurrent token eviction.
		$query = $this->db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $this->db->options, $name );
		$value = $this->db->get_var( $query );
		if ( null === $value && $create ) {
			$this->db->query(
				$this->db->prepare(
					"INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
					$this->db->options,
					$name,
					bin2hex( random_bytes( 32 ) )
				)
			);
			$value = $this->db->get_var( $query );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL

		if ( null === $value && ! $create && '' === $this->db->last_error ) {
			return null;
		}
		if ( ! is_string( $value ) || ! preg_match( '/^[a-f0-9]{64}$/D', $value ) ) {
			throw new \RuntimeException( 'Cannot read the catalogue storage key.' );
		}

		return $value;
	}

	/** Records the first directory before an opted-in account can publish to it. */
	private function remember_root( string $root, string $key ): void {
		$marker = $root . '/' . self::scope_filename( $key );
		// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- Mark the exact namespace so an unrelated directory cannot be adopted.
		if ( is_link( $root ) || is_link( $marker ) || ( ! is_file( $marker ) && ! @touch( $marker ) ) ) {
			throw new \RuntimeException( 'Cannot mark the catalogue asset directory.' );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- An existing location must never be replaced by a racing writer.
		$result = $this->db->query( $this->db->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $this->db->options, $this->options . 'feed_asset_root', $root ) );
		if ( false === $result || $root !== $this->stored_root() ) {
			throw new \RuntimeException( 'Cannot record the catalogue asset directory.' );
		}
	}

	private function stored_root(): ?string {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Bypass the options cache for consistent cross-process storage ownership.
		$root = $this->db->get_var( $this->db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $this->db->options, $this->options . 'feed_asset_root' ) );
		if ( '' !== $this->db->last_error ) {
			throw new \RuntimeException( 'Cannot read the catalogue asset directory.' );
		}
		return $root;
	}

	/**
	 * Uses the persistent uploads base even when WordPress changes its release path.
	 *
	 * @param string $key                Site and plugin storage key.
	 * @param bool   $persist_relocation Record the relocated root.
	 * @return string
	 */
	private function root( string $key, bool $persist_relocation = true ): string {
		$directory = '/woodev-feed-' . hash( 'sha256', $key );
		$saved     = $this->stored_root();
		if ( null !== $saved && substr( $saved, -strlen( $directory ) ) !== $directory ) {
			throw new \RuntimeException( 'Invalid recorded catalogue asset directory.' );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The previous host's path may lie outside open_basedir.
		if ( null !== $saved && @is_dir( $saved ) ) {
			if ( ! self::has_scope( $saved, $key ) ) {
				throw new \RuntimeException( 'Cannot verify ownership of the recorded catalogue asset directory.' );
			}
			return $saved;
		}

		$uploads = wp_upload_dir( null, false );
		$base    = (string) apply_filters( 'woodev_marketplace_feed_directory', $uploads['basedir'] );
		if ( '' === $base ) {
			if ( null !== $saved ) {
				return $saved;
			}
			throw new \RuntimeException( 'The catalogue storage directory is unavailable.' );
		}

		$candidate = rtrim( $base, '/\\' ) . $directory;
		if ( null === $saved ) {
			return $candidate;
		}

		// A generic storage lock alone cannot establish that the copied namespace belongs to this plugin.
		if ( $candidate === $saved || ! self::has_scope( $candidate, $key )
			|| is_link( $candidate . '/storage.lock' ) || ! is_file( $candidate . '/storage.lock' ) ) {
			return $saved;
		}

		if ( ! $persist_relocation ) {
			return $candidate;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Replace only the exact old location read above.
		$result = $this->db->query( $this->db->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND BINARY option_value = %s', $this->db->options, $candidate, $this->options . 'feed_asset_root', $saved ) );
		if ( false === $result || $candidate !== $this->stored_root() ) {
			throw new \RuntimeException( 'Cannot record the relocated catalogue asset directory.' );
		}
		return $candidate;
	}

	/** Keep the erase retryable when the recorded namespace cannot be located. */
	private function root_for_erase( string $key ): string {
		$root = $this->root( $key );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A previous host's path can be outside open_basedir.
		if ( null !== $this->stored_root() && ! @is_dir( $root ) ) {
			throw new \RuntimeException( 'Cannot locate the recorded catalogue asset directory for erasure.' );
		}
		return $root;
	}

	private static function has_scope( string $root, string $key ): bool {
		$marker = $root . '/' . self::scope_filename( $key );
		return ! is_link( $root ) && ! is_link( $marker ) && is_file( $marker );
	}

	private static function scope_filename( string $key ): string {
		return 'scope-' . hash_hmac( 'sha256', 'feed-root', $key );
	}

	/**
	 * Derives a private path independently of the public token and root directory name.
	 *
	 * @param string $root       Plugin storage directory.
	 * @param string $key        Site storage key.
	 * @param int    $account_id Account id.
	 * @return string
	 */
	private static function account_path( string $root, string $key, int $account_id ): string {
		return $root . '/' . hash_hmac( 'sha256', (string) $account_id, $key );
	}

	/** Waits for streams that opened before the address was revoked. */
	private static function remove_retired_directory( string $path ): void {
		if ( ! is_link( $path ) && is_dir( $path ) ) {
			Feed_Files::locked( $path, 'readers.lock', LOCK_EX, static fn() => self::remove_tree( $path ), false );
			return;
		}
		self::remove_tree( $path );
	}

	/**
	 * Removes only files under the opaque directory and never follows symlinks.
	 *
	 * @param string $path File or directory.
	 * @return void
	 */
	private static function remove_tree( string $path ): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- Check every local filesystem operation and retain the key on failure for retry.
		if ( ! is_link( $path ) && is_dir( $path ) ) {
			foreach ( new \FilesystemIterator( $path ) as $entry ) {
				self::remove_tree( $entry->getPathname() );
			}
			if ( ! @rmdir( $path ) && is_dir( $path ) ) {
				throw new \RuntimeException( 'Cannot remove the catalogue storage directory.' );
			}
		} elseif ( ( is_link( $path ) || file_exists( $path ) ) && ! @unlink( $path ) && ( is_link( $path ) || file_exists( $path ) ) ) {
			throw new \RuntimeException( 'Cannot remove a stored catalogue file.' );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged
	}
}
