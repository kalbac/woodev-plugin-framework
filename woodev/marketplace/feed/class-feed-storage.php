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
		return $this->key( $this->token_option( $account_id ), $create );
	}

	/**
	 * Resolves the account's private files. Serving and background rebuilds never issue a token.
	 *
	 * @since 2.1.56
	 *
	 * @param int  $account_id Account id.
	 * @param bool $create     Provision the site key and token if absent.
	 * @return Feed_Files|null
	 */
	public function files( int $account_id, bool $create = false ): ?Feed_Files {
		$key   = $this->key( $this->options . 'feed_storage_key', $create );
		$token = $this->token( $account_id, $create );
		if ( null === $key || null === $token ) {
			return null;
		}

		$root = self::root( $key );
		if ( $create && ! wp_mkdir_p( $root ) ) {
			throw new \RuntimeException( 'Cannot initialize the private catalogue directory.' );
		}

		return new Feed_Files(
			$root,
			self::account_path( $root, $key, $account_id ),
			fn(): bool => $token === $this->token( $account_id ) && $key === $this->key( $this->options . 'feed_storage_key', false )
		);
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

		$root = self::root( $key );
		Feed_Files::locked(
			$root,
			'storage.lock',
			LOCK_EX,
			function () use ( $root, $key, $account_id ): void {
				self::remove_tree( self::account_path( $root, $key, $account_id ) );
				delete_option( $this->token_option( $account_id ) );
				if ( null !== $this->token( $account_id ) ) {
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

		$root = self::root( $key );
		if ( is_dir( $root ) ) {
			Feed_Files::locked(
				$root,
				'storage.lock',
				LOCK_EX,
				function () use ( $root ): void {
					foreach ( new \FilesystemIterator( $root ) as $entry ) {
						if ( 'storage.lock' !== $entry->getFilename() ) {
							self::remove_tree( $entry->getPathname() );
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

	/**
	 * Uses the persistent uploads base even when WordPress changes its release path.
	 *
	 * @param string $key Site and plugin storage key.
	 * @return string
	 */
	private static function root( string $key ): string {
		$uploads = wp_upload_dir( null, false );
		$base    = (string) apply_filters( 'woodev_marketplace_feed_directory', $uploads['basedir'] );
		if ( '' === $base ) {
			throw new \RuntimeException( 'The catalogue storage directory is unavailable.' );
		}

		return rtrim( $base, '/\\' ) . '/woodev-feed-' . hash( 'sha256', $key );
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
