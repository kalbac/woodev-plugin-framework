<?php
/**
 * The options API over an options table and an object cache of its own.
 *
 * @package Woodev\Tests\Unit\Marketplace
 */

namespace Woodev\Tests\Unit\Marketplace\Support;

use Brain\Monkey\Functions;

/**
 * For code that writes options by SQL ({@see \Woodev\Framework\Marketplace\Data\Claimed_Writes}) and reads them by `get_option()`:
 * both meet in one table of the SQLite database, behind a cache that behaves as WordPress's does — a read keeps the value,
 * `update_option()` publishes it, `wp_cache_delete()` drops it.
 */
trait Sqlite_Options {
	/**
	 * The object cache of the options, name => value.
	 *
	 * @var array<string,mixed>
	 */
	private $option_cache = [];

	/**
	 * Creates the table and stubs the functions.
	 *
	 * @param Sqlite_Wpdb $db Database.
	 * @return void
	 */
	private function install_options( Sqlite_Wpdb $db ): void {
		$db->options        = 'wp_options';
		$this->option_cache = [];
		$db->define( 'CREATE TABLE wp_options (option_name TEXT PRIMARY KEY, option_value TEXT, autoload TEXT)' );

		Functions\when( 'maybe_serialize' )->alias( 'serialize' );
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'wp_cache_delete' )->alias(
			function ( $key, $group = '' ): bool {
				if ( 'options' === $group ) {
					unset( $this->option_cache[ $key ] );
				}

				return true;
			}
		);
		Functions\when( 'get_option' )->alias(
			function ( string $name, $fallback = false ) {
				if ( ! array_key_exists( $name, $this->option_cache ) ) {
					$stored = $this->stored_option( $name );

					if ( null === $stored ) {
						return $fallback;
					}

					$this->option_cache[ $name ] = $stored;
				}

				return $this->option_cache[ $name ];
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( string $name, $value ): bool {
				$this->db->replace(
					'wp_options',
					[
						'option_name'  => $name,
						'option_value' => serialize( $value ),
						'autoload'     => 'no',
					]
				);
				$this->option_cache[ $name ] = $value;

				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( string $name ): bool {
				$this->db->query( $this->db->prepare( 'DELETE FROM wp_options WHERE option_name = %s', $name ) );
				unset( $this->option_cache[ $name ] );

				return true;
			}
		);
	}

	/**
	 * What the database holds of an option, past the cache.
	 *
	 * @param string $name Option name.
	 * @return mixed Null when there is no row.
	 */
	private function stored_option( string $name ) {
		$rows = $this->db->rows( $this->db->prepare( 'SELECT option_value FROM wp_options WHERE option_name = %s', $name ) );

		return [] === $rows ? null : unserialize( $rows[0]['option_value'] );
	}
}
