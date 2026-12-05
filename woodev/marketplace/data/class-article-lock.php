<?php
/**
 * The MySQL lock of an account's articles.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Data;

defined( 'ABSPATH' ) || exit;

/**
 * Serialises «is this article free?» with the write that gives it away: without it two requests can both pass the check, one saving an
 * article change and another giving the same article to a second product. `GET_LOCK( name, WAIT )` per account, the name scoped by
 * database and links table because lock names are server-wide; MySQL frees it when the connection closes, and the unique
 * `(account, article)` index stays the last guard.
 *
 * @since 2.1.39
 */
final class Article_Lock {
	/**
	 * Seconds another request's article write is waited for.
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
	 * Creates the lock of one marketplace's articles.
	 *
	 * @since 2.1.39
	 *
	 * @param \wpdb  $db    Database.
	 * @param string $table Full name of the links table.
	 */
	public function __construct( \wpdb $db, string $table ) {
		$this->db    = $db;
		$this->scope = substr( md5( ( defined( 'DB_NAME' ) ? (string) DB_NAME : '' ) . '|' . $table ), 0, 16 );
	}

	/**
	 * Runs a check and its write while no other request does the same for the account. A transaction of the work must begin and end
	 * inside it, so the next holder reads what was committed.
	 *
	 * @since 2.1.39
	 *
	 * @param int      $account_id Account id.
	 * @param callable $work       The check and the write; whatever it returns is returned.
	 * @return mixed
	 * @throws Persistence_Exception When the lock is not granted in time; nothing has run then.
	 */
	public function run( int $account_id, callable $work ) {
		$name = $this->name( $account_id );

		if ( '1' !== (string) $this->db->get_var( $this->db->prepare( 'SELECT GET_LOCK(%s, %d)', $name, self::WAIT ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A server-side lock, not data: nothing to cache.
			throw Persistence_Exception::database( 'an article: another request is changing the articles of the account', (string) $this->db->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		try {
			return $work();
		} finally {
			$this->db->query( $this->db->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Releases a server-side lock: nothing to cache.
		}
	}

	/**
	 * Returns the lock's name for one account, under MySQL's 64 characters.
	 *
	 * @param int $account_id Account id.
	 * @return string
	 */
	private function name( int $account_id ): string {
		return 'woodev_article_' . $account_id . '_' . $this->scope;
	}
}
