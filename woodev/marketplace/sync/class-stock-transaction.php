<?php
/**
 * One database transaction around a stock write and its accounting.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Sync;

use Woodev\Framework\Marketplace\Data\Persistence_Exception;

defined( 'ABSPATH' ) || exit;

/**
 * Couples a WooCommerce stock write with the accounting row that records it. Both are rows of the same database, so one
 * transaction makes them one fact: a process that dies between the two writes never commits, the server rolls both back when
 * the connection drops, and the retry starts from the state before the line. Everything WooCommerce writes inside — the product
 * save, the lookup table, the `sync_state` intent recorded by its stock hook — goes with them.
 *
 * Limits: tables on MyISAM ignore transactions (WordPress creates InnoDB tables by default); `START TRANSACTION` commits a
 * transaction the caller had open, so this is used only from background jobs, which open none.
 *
 * Not final: a test replaces it to show what happens without the transaction.
 *
 * @since 2.1.0
 */
class Stock_Transaction {
	/**
	 * Works running inside a transaction of this class right now.
	 *
	 * @var int
	 */
	private static $running = 0;

	/**
	 * Database.
	 *
	 * @var \wpdb
	 */
	private $db;

	/**
	 * Creates the wrapper.
	 *
	 * @since 2.1.0
	 *
	 * @param \wpdb $db Database.
	 */
	public function __construct( \wpdb $db ) {
		$this->db = $db;
	}

	/**
	 * Runs work in a transaction: commits when it returns, rolls back and rethrows when it throws.
	 *
	 * @since 2.1.0
	 *
	 * @param callable $work    `function (): mixed`.
	 * @param int[]    $touched Product ids whose caches are dropped after a rollback, so this process reads the stock again.
	 * @return mixed What the work returned.
	 * @throws \RuntimeException When the database refused to begin or commit.
	 * @throws \Throwable What the work threw.
	 */
	public function run( callable $work, array $touched = [] ) {
		if ( ! $this->begin() ) {
			throw new Persistence_Exception( 'The stock transaction could not begin: ' . $this->db->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		++self::$running;

		try {
			$result = call_user_func( $work );
		} catch ( \Throwable $e ) {
			$this->rollback_and_forget( $touched );

			throw $e;
		} finally {
			--self::$running;
		}

		try {
			$committed = $this->commit();
		} catch ( \Throwable $e ) {
			$this->rollback_and_forget( $touched );

			throw $e;
		}

		if ( ! $committed ) {
			self::forget( $touched );

			throw new Persistence_Exception( 'The stock transaction could not be committed: ' . $this->db->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		return $result;
	}

	/**
	 * Tells whether the caller runs inside such a transaction. A refused write there must reach {@see self::run()}: the server may
	 * have rolled the whole transaction back with it, and work that went on would be committed without what came before.
	 *
	 * @since 2.1.32
	 *
	 * @return bool
	 */
	public static function is_running(): bool {
		return self::$running > 0;
	}

	/**
	 * Opens the transaction.
	 *
	 * @since 2.1.28
	 *
	 * @return bool False when the database refused.
	 */
	protected function begin(): bool {
		return false !== $this->db->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A transaction statement.
	}

	/**
	 * Commits the transaction.
	 *
	 * @since 2.1.28
	 *
	 * @return bool False when the database refused.
	 */
	protected function commit(): bool {
		return false !== $this->db->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A transaction statement.
	}

	/**
	 * Rolls the transaction back.
	 *
	 * @since 2.1.28
	 *
	 * @return void
	 */
	protected function rollback(): void {
		$this->db->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A transaction statement.
	}

	/**
	 * Rolls back without replacing the write failure and drops stock caches even if SQL is unavailable.
	 *
	 * @param int[] $product_ids Product ids touched by the transaction.
	 * @return void
	 */
	private function rollback_and_forget( array $product_ids ): void {
		try {
			$this->rollback();
		} catch ( \Throwable $rollback_failure ) {
			self::forget( $product_ids, false );
			return;
		}

		self::forget( $product_ids );
	}

	/**
	 * Drops the cached stock of products a rolled-back transaction had written.
	 *
	 * @param int[] $product_ids Product ids.
	 * @param bool  $clean_posts Whether to run the full WordPress post-cache cleanup.
	 * @return void
	 */
	private static function forget( array $product_ids, bool $clean_posts = true ): void {
		foreach ( $product_ids as $product_id ) {
			wp_cache_delete( (int) $product_id, 'post_meta' );
			if ( $clean_posts ) {
				clean_post_cache( (int) $product_id );
			} else {
				// clean_post_cache() can read from the database, which rejected the rollback.
				wp_cache_delete( (int) $product_id, 'posts' );
			}
			\WC_Cache_Helper::invalidate_cache_group( 'product_' . (int) $product_id );
		}
	}
}
