<?php
/**
 * Woodev Order Lock
 *
 * A per-order MySQL named lock (`GET_LOCK` / `RELEASE_LOCK`) shared by every framework path that
 * must not run twice at once for the same order: the wizard's save
 * ({@see \Woodev\Framework\Shipping\Admin\Orders\Order_Editor::update()}, #981) and the carrier
 * export ({@see Abstract_Shipment_Handler::export()}, #945).
 *
 * @since 2.0.2
 */

namespace Woodev\Framework\Shipping\Order;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
} // Exit if accessed directly

if ( ! class_exists( '\\Woodev\\Framework\\Shipping\\Order\\Order_Lock' ) ) :

	/**
	 * One named lock per (scope, order, database).
	 *
	 * MySQL grants a name to ONE connection at a time and frees it the moment that connection
	 * closes, so a request that died holding the lock blocks nobody. Holding two names at once
	 * on one connection needs MySQL 5.7+ / MariaDB 10.0.2+ — the same floor the wizard's lock
	 * already required.
	 *
	 * @since 2.0.2
	 */
	final class Order_Lock {
		/**
		 * The lock's name for one order.
		 *
		 * Scoped to the database and the table prefix: MySQL lock names are server-wide, and
		 * without the digest two sites on one server (or the blogs of a multisite) would block
		 * each other's orders that happen to share an id. Names are at most 64 characters (MySQL
		 * 5.7+, MariaDB 10.0.2+); with a short scope this shape stays under that for any order id.
		 *
		 * @since 2.0.2
		 *
		 * @param string $scope    what is being serialised, e.g. `edit` or `export`; `[a-z0-9_]` only.
		 * @param int    $order_id the order.
		 * @return string
		 */
		public static function name( string $scope, int $order_id ): string {
			global $wpdb;

			return 'woodev_order_' . $scope . '_' . $order_id . '_' . substr( md5( (string) $wpdb->dbname . '|' . (string) $wpdb->prefix ), 0, 16 );
		}

		/**
		 * Takes the lock, waiting up to `$timeout` seconds (`0` = do not wait).
		 *
		 * One `SELECT GET_LOCK()` on the request's own database connection.
		 *
		 * @since 2.0.2
		 *
		 * @param string $scope    see {@see self::name()}.
		 * @param int    $order_id the order.
		 * @param int    $timeout  seconds to wait for a lock another request holds.
		 * @return bool whether the lock is held; false on a timeout or a database error.
		 */
		public static function acquire( string $scope, int $order_id, int $timeout ): bool {
			global $wpdb;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a server-side lock, not data: nothing to cache.
			$granted = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::name( $scope, $order_id ), $timeout ) );

			return '1' === (string) $granted;
		}

		/**
		 * Acquires a new lock and returns its connection id in the same statement.
		 *
		 * @since 2.1.71
		 *
		 * @param string $scope    See {@see self::name()}.
		 * @param int    $order_id The order.
		 * @return int The connection id, or zero when no new lock was taken.
		 */
		public static function acquire_once( string $scope, int $order_id ): int {
			global $wpdb;

			$name = self::name( $scope, $order_id );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A connection lock, not data.
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT IF(IS_USED_LOCK(%s) = CONNECTION_ID(), NULL, IF(GET_LOCK(%s, 0) = 1, CONNECTION_ID(), NULL))', $name, $name ) );
		}

		/**
		 * Checks that the current connection still owns the order lock.
		 *
		 * @since 2.1.71
		 *
		 * @param string $scope    See {@see self::name()}.
		 * @param int    $order_id The order.
		 * @param int    $owner    The original connection id, or zero to check the current connection only.
		 * @return bool
		 */
		public static function is_held( string $scope, int $order_id, int $owner = 0 ): bool {
			global $wpdb;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A connection lock, not data.
			return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID() AND (%d = 0 OR CONNECTION_ID() = %d)', self::name( $scope, $order_id ), $owner, $owner ) );
		}

		/**
		 * Releases a lock taken by {@see self::acquire()}.
		 *
		 * @since 2.0.2
		 *
		 * @param string $scope    see {@see self::name()}.
		 * @param int    $order_id the order.
		 * @param int    $owner    When set, release only on that original connection (since 2.1.71).
		 * @return void
		 */
		public static function release( string $scope, int $order_id, int $owner = 0 ): void {
			global $wpdb;

			if ( $owner > 0 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Keep the ownership check in the statement wpdb may replay.
				$wpdb->query( $wpdb->prepare( 'SELECT IF(CONNECTION_ID() = %d, RELEASE_LOCK(%s), NULL)', $owner, self::name( $scope, $order_id ) ) );
				return;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- releases a server-side lock: nothing to cache.
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::name( $scope, $order_id ) ) );
		}
	}

endif;
