<?php
/**
 * Removal of a marketplace plugin's data when the merchant deletes the plugin.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Data;

use Woodev\Framework\Marketplace\Feed\Feed_Storage;

use Woodev\Framework\Marketplace\Settings\Effective_Settings;
use Woodev\Framework\Marketplace\Settings\Extension_Field;

defined( 'ABSPATH' ) || exit;

/**
 * Drops the plugin's tables (the stored cards list with them), its product meta, its option family and its transients.
 *
 * Called only by the plugin's `uninstall.php`, which WordPress runs when the plugin is deleted from the Plugins screen.
 * Deactivation never reaches this class. It needs no loaded plugin: the caller gives the marketplace id and the plugin id.
 *
 * It removes nothing unless the merchant switched «Удалять данные при удалении плагина» on (the Advanced settings section,
 * off by default): like every WooCommerce extension, a deleted plugin keeps its data until the merchant asks otherwise.
 *
 * The options go with the tables: `woodev_{plugin id}_version` would otherwise survive and make a later reinstall look like an
 * installed plugin, so the tables would not be created again.
 *
 * @since 2.0.29
 */
final class Uninstaller {
	/**
	 * Setting id of the «delete the data on uninstall» toggle; the Advanced section registers it under this id.
	 *
	 * @since 2.1.2
	 */
	public const DELETE_DATA_SETTING = 'advanced_delete_data_on_uninstall';

	/**
	 * Suffix of the option that lists every table ever created for the plugin; {@see self::option_prefix()} goes in front.
	 *
	 * @since 2.1.39
	 *
	 * @var string
	 */
	public const TABLES_OPTION = 'schema_tables';

	/**
	 * Names the option family of a plugin: `woodev_` plus the plugin id, which is also what `Woodev_Plugin` uses.
	 *
	 * @since 2.0.29
	 *
	 * @param string $plugin_id Plugin id, e.g. `ozon-seller`.
	 * @return string e.g. `woodev_ozon-seller_`.
	 */
	public static function option_prefix( string $plugin_id ): string {
		return 'woodev_' . $plugin_id . '_';
	}

	/**
	 * Whether the merchant asked for the plugin's data to go with the plugin (stored as `yes`, absent means no).
	 *
	 * @since 2.1.2
	 *
	 * @param string $plugin_id Plugin id (the option family).
	 * @return bool
	 */
	public static function deletes_data( string $plugin_id ): bool {
		return 'yes' === get_option( self::option_prefix( $plugin_id ) . self::DELETE_DATA_SETTING, 'no' );
	}

	/**
	 * Adds the schema's tables to the plugin's record of tables ever created.
	 *
	 * The copy of the framework that creates the tables (the newest one on the site) is not always the copy that removes them:
	 * `uninstall.php` loads the copy bundled in the deleted plugin when no other plugin is active, and that copy's {@see Schema}
	 * knows nothing about a table added later. The record is how {@see self::run()} learns about it. Names are only ever added,
	 * so an older copy running its own upgrade does not forget the newer tables.
	 *
	 * @since 2.1.39
	 *
	 * @param Schema $schema    The marketplace's schema.
	 * @param string $plugin_id Plugin id (the option family).
	 * @return void
	 */
	public static function remember_tables( Schema $schema, string $plugin_id ): void {
		$recorded = self::recorded_table_keys( $plugin_id );
		$keys     = array_values( array_unique( array_merge( $recorded, $schema->table_keys() ) ) );

		if ( $keys !== $recorded ) {
			update_option( self::option_prefix( $plugin_id ) . self::TABLES_OPTION, $keys, false );
		}
	}

	/**
	 * Reads the record of {@see self::remember_tables()}. Anything that is not a plain table name is ignored: these words end up
	 * in a `DROP TABLE`.
	 *
	 * @param string $plugin_id Plugin id (the option family).
	 * @return string[] Table names without any prefix.
	 */
	private static function recorded_table_keys( string $plugin_id ): array {
		$stored = get_option( self::option_prefix( $plugin_id ) . self::TABLES_OPTION, [] );

		return array_values(
			array_filter(
				is_array( $stored ) ? $stored : [],
				static function ( $key ): bool {
					return is_string( $key ) && 1 === preg_match( '/^[a-z][a-z0-9_]*$/D', $key );
				}
			)
		);
	}

	/**
	 * Full names of the tables to drop: those of this copy's schema and those recorded by whichever copy created them. A recorded
	 * name is always placed under the marketplace's own table prefix, so the record cannot reach a table outside it.
	 *
	 * @param string $prefix    `$wpdb->prefix`.
	 * @param Schema $schema    The marketplace's schema.
	 * @param string $plugin_id Plugin id (the option family).
	 * @return string[]
	 */
	private static function marketplace_table_names( string $prefix, Schema $schema, string $plugin_id ): array {
		$recorded = array_map(
			static function ( string $key ) use ( $schema, $prefix ): string {
				return $schema->table_name( $key, $prefix );
			},
			self::recorded_table_keys( $plugin_id )
		);

		return array_values( array_unique( array_merge( $schema->table_names( $prefix ), $recorded ) ) );
	}

	/**
	 * Drops the tables and deletes the product meta and the options — when the merchant switched the data deletion on.
	 *
	 * Options go through `delete_option()`, not a direct `DELETE`: with a persistent object cache the cached `…_version` would
	 * survive the row, a reinstall would read it as "already installed" and never recreate the tables.
	 *
	 * @since 2.0.29
	 *
	 * @param \wpdb    $wpdb         Database handle.
	 * @param Schema   $schema       The marketplace's schema.
	 * @param string   $plugin_id    Plugin id (the option family).
	 * @param string[] $extra_tables Full names of tables the plugin owns beyond the framework's set (its v1 tables).
	 * @return void
	 */
	public static function run( $wpdb, Schema $schema, string $plugin_id, array $extra_tables = [] ): void {
		if ( ! self::deletes_data( $plugin_id ) ) {
			return;
		}

		$tables = self::marketplace_table_names( $wpdb->prefix, $schema, $plugin_id );
		if ( in_array( $schema->table_name( 'feed_items', $wpdb->prefix ), $tables, true ) ) {
			( new Feed_Storage( $wpdb, self::option_prefix( $plugin_id ) ) )->remove_all();
		}

		foreach ( array_merge( $tables, $extra_tables ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		// The articles chosen on the product tab live on the products; they go with the plugin.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( Pinned_Offer_Id::meta_prefix( $schema->marketplace_id() ) ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		// So do the values of the fields an adapter added to the product tab (`Settings_Extension`, 2.1.7).
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( Extension_Field::product_meta_key( $schema->marketplace_id(), '' ) ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		$family = $wpdb->esc_like( self::option_prefix( $plugin_id ) ) . '%';
		$names  = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $family, '\\_transient\\_' . $family, '\\_transient\\_timeout\\_' . $family ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( (array) $names as $name ) {
			delete_option( $name );
		}

		// The «Общие» defaults are named by the adapter id (an account knows its adapter, not its plugin), so the family above misses them.
		delete_option( Effective_Settings::option_name( $schema->marketplace_id() ) );
	}
}
