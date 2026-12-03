<?php
/**
 * The MySQL lock of a task's poll queue.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * `GET_LOCK( name, WAIT )` per task, on the {@see Bulk_Run_Lock} pattern: the name is scoped by database and by the task table's
 * own name, because lock names are server-wide, and MySQL frees it when the connection closes.
 *
 * @since 2.1.36
 */
final class Poll_Queue_Lock implements Poll_Queue_Locking {
	/**
	 * Seconds another request's scheduling is waited for.
	 */
	private const WAIT = 5;

	/**
	 * Database.
	 *
	 * @var \wpdb
	 */
	private $db;

	/**
	 * Part of the lock name that tells sites and marketplaces apart.
	 *
	 * @var string
	 */
	private $scope;

	/**
	 * Creates the lock of one marketplace's tasks.
	 *
	 * @since 2.1.36
	 *
	 * @param \wpdb  $db    Database.
	 * @param string $table Full name of the tasks table.
	 */
	public function __construct( \wpdb $db, string $table ) {
		$this->db    = $db;
		$this->scope = substr( md5( ( defined( 'DB_NAME' ) ? (string) DB_NAME : '' ) . '|' . $table ), 0, 16 );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.1.36
	 *
	 * @param int $task_id Task id.
	 * @return bool
	 */
	public function acquire( int $task_id ): bool {
		return '1' === (string) $this->db->get_var( $this->db->prepare( 'SELECT GET_LOCK(%s, %d)', $this->name( $task_id ), self::WAIT ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A server-side lock, not data: nothing to cache.
	}

	/**
	 * {@inheritDoc}
	 *
	 * @since 2.1.36
	 *
	 * @param int $task_id Task id.
	 * @return void
	 */
	public function release( int $task_id ): void {
		$this->db->query( $this->db->prepare( 'SELECT RELEASE_LOCK(%s)', $this->name( $task_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Releases a server-side lock: nothing to cache.
	}

	/**
	 * Returns the lock's name for one task, under MySQL's 64 characters.
	 *
	 * @param int $task_id Task id.
	 * @return string
	 */
	private function name( int $task_id ): string {
		return 'woodev_poll_' . $task_id . '_' . $this->scope;
	}
}
