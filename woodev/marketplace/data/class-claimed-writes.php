<?php
/**
 * The writes of a run that holds the account claim.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Data;

defined( 'ABSPATH' ) || exit;

/**
 * Every write carries the claim in its own statement, as the fenced writes of {@see Wpdb_Link_Store} do, so a run whose claim was
 * taken over changes nothing. There is deliberately no transaction around several of them: `wpdb` reconnects and repeats a
 * statement after a dropped connection, and the repeated one would run outside the transaction and its locks.
 *
 * Options are written by the same kind of statement instead of `update_option()`, which publishes to the object cache whatever the
 * database does with the value: here the cached value is only ever dropped, after the statement.
 *
 * @since 2.1.39
 */
final class Claimed_Writes {
	/**
	 * Database.
	 *
	 * @var \wpdb
	 */
	private $db;

	/**
	 * The run's claim.
	 *
	 * @var Claim_Fence
	 */
	private $fence;

	/**
	 * Account id.
	 *
	 * @var int
	 */
	private $account_id;

	/**
	 * Unix time: `function (): int`.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Creates the writes of one run.
	 *
	 * @since 2.1.39
	 *
	 * @param \wpdb       $db         Database.
	 * @param Claim_Fence $fence      The run's claim.
	 * @param int         $account_id Account id.
	 * @param callable    $clock      `function (): int`, the time the claim's expiry is read against.
	 */
	public function __construct( \wpdb $db, Claim_Fence $fence, int $account_id, callable $clock ) {
		$this->db         = $db;
		$this->fence      = $fence;
		$this->account_id = $account_id;
		$this->clock      = $clock;
	}

	/**
	 * Drops what the object cache holds of an option, so the next read is the database's.
	 *
	 * @since 2.1.39
	 *
	 * @param string $name Option name.
	 * @return void
	 */
	public static function forget_cached( string $name ): void {
		wp_cache_delete( $name, 'options' );

		$missing = wp_cache_get( 'notoptions', 'options' );

		if ( is_array( $missing ) && isset( $missing[ $name ] ) ) {
			unset( $missing[ $name ] );
			wp_cache_set( 'notoptions', $missing, 'options' );
		}
	}

	/**
	 * The `EXISTS (…)` condition a statement carries: true while the account row holds the run's unexpired claim.
	 *
	 * @since 2.1.39
	 *
	 * @return string Prepared SQL.
	 */
	public function condition(): string {
		return 'EXISTS (SELECT 1 ' . $this->claim_row() . ')';
	}

	/**
	 * Whether the run still holds the claim. A fenced statement that changed nothing does not say why, so a run asks after its writes.
	 *
	 * @since 2.1.39
	 *
	 * @return bool False when the claim was taken over or has expired, or cannot be read.
	 */
	public function held(): bool {
		return null !== $this->db->get_var( 'SELECT 1 ' . $this->claim_row() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Prepared in self::claim_row().
	}

	/**
	 * Stores an option that is not autoloaded, if the claim is still the run's.
	 *
	 * @since 2.1.39
	 *
	 * @param string              $name  Option name.
	 * @param array<string,mixed> $value Value.
	 * @return void
	 * @throws Persistence_Exception When the database refuses the write.
	 */
	public function save_option( string $name, array $value ): void {
		$sql = $this->db->prepare( 'INSERT INTO %i (option_name, option_value, autoload) SELECT %s, %s, %s ', $this->db->options, $name, maybe_serialize( $value ), 'no' )
			. $this->claim_row()
			. ' ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)';

		$this->write_option( $name, $sql );
	}

	/**
	 * Deletes an option, if the claim is still the run's.
	 *
	 * @since 2.1.39
	 *
	 * @param string $name Option name.
	 * @return void
	 * @throws Persistence_Exception When the database refuses the delete.
	 */
	public function delete_option( string $name ): void {
		$this->write_option( $name, $this->db->prepare( 'DELETE FROM %i WHERE option_name = %s AND ', $this->db->options, $name ) . $this->condition() );
	}

	/**
	 * Runs a fenced statement on one option, then drops its cached value.
	 *
	 * @param string $name Option name.
	 * @param string $sql  Prepared statement.
	 * @return void
	 * @throws Persistence_Exception When the database refuses it.
	 */
	private function write_option( string $name, string $sql ): void {
		$done = $this->db->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- Built of prepared parts.

		self::forget_cached( $name );

		if ( false === $done ) {
			throw Persistence_Exception::database( 'a record of the account', (string) $this->db->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}
	}

	/**
	 * `FROM … WHERE` of the account row while it carries the run's unexpired claim.
	 *
	 * @return string Prepared SQL.
	 */
	private function claim_row(): string {
		return $this->db->prepare(
			'FROM %i AS claim_owner WHERE claim_owner.account_id = %d AND claim_owner.claim_token = %s AND claim_owner.claim_until > %s',
			$this->fence->table(),
			$this->account_id,
			$this->fence->token(),
			gmdate( 'Y-m-d H:i:s', (int) call_user_func( $this->clock ) )
		);
	}
}
