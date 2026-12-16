<?php
/**
 * An order store that can fence a versioned write across a database reconnect.
 *
 * @package Woodev\Framework
 */

namespace Woodev\Framework\Marketplace\Orders;

defined( 'ABSPATH' ) || exit;

/**
 * Optional store contract for Registry_Order_Writer::upsert_versioned().
 *
 * @since 2.1.61
 */
interface Versioned_Order_Store extends Order_Store {
	/**
	 * Protects the claimed write and its cleanup from SQL replay if the database connection is lost.
	 *
	 * @since 2.1.61
	 *
	 * @param \wpdb    $claim_db Database connection used for the posting claim and the order save.
	 * @param string   $key      Group key.
	 * @param callable $write    The claimed write.
	 * @return \WC_Order
	 */
	public function with_write_fence( \wpdb $claim_db, string $key, callable $write ): \WC_Order;
}
