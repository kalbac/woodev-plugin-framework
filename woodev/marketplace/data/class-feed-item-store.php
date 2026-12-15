<?php
/**
 * Stored catalogue file items.
 *
 * @package Woodev\Framework\Marketplace\Data
 */

namespace Woodev\Framework\Marketplace\Data;

defined( 'ABSPATH' ) || exit;

/**
 * Stores a submitted batch in one statement and reads bounded keyset pages.
 *
 * @since 2.1.56
 */
final class Feed_Item_Store {
	private \wpdb $db;

	private string $table;

	/**
	 * Creates the store for one adapter.
	 *
	 * @since 2.1.56
	 *
	 * @param \wpdb  $db    Database.
	 * @param string $table Full feed_items table name.
	 */
	public function __construct( \wpdb $db, string $table ) {
		$this->db    = $db;
		$this->table = $table;
	}

	/**
	 * Upserts one submitted export batch. The caller serializes changes with assembly.
	 *
	 * @since 2.1.56
	 *
	 * @param int                            $account_id Account id.
	 * @param array<int,array<string,mixed>> $items      Items by link id.
	 * @param callable                       $hold       Renews the export claim immediately before writing.
	 * @return void
	 */
	public function put( int $account_id, array $items, callable $hold ): void {
		if ( [] === $items ) {
			return;
		}

		$values = [];
		$args   = [];

		foreach ( $items as $link_id => $row ) {
			$item    = self::encode_item( $row );
			$article = $row['article'];

			$values[] = '(%d, %d, %s, %s, %s, %s)';
			array_push( $args, $account_id, $link_id, hash( 'sha256', $article ), $article, $item, $row['price'] );
		}

		$tuples = implode( ', ', $values );
		$hold();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- The table and placeholder tuples are generated here. Every value is prepared.
		$result = $this->db->query(
			$this->db->prepare(
				"INSERT INTO {$this->table} (account_id, link_id, article_hash, article, item, price) VALUES {$tuples}
			ON DUPLICATE KEY UPDATE
				listing_id = IF(link_id = VALUES(link_id), listing_id, ''),
				link_id = VALUES(link_id), item = VALUES(item), price = VALUES(price), removed_at = 0, removed_reason = '', closed_at = 0",
				$args
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL

		if ( false === $result ) {
			throw new Persistence_Exception( 'Could not store the catalogue file items.' );
		}
	}

	/**
	 * Validates one item both when it is built and again at the database boundary.
	 *
	 * @since 2.1.56
	 *
	 * @param array<string,mixed> $row Item envelope.
	 * @return string Encoded snapshot.
	 * @throws \InvalidArgumentException When this item cannot be stored.
	 */
	public static function encode_item( array $row ): string {
		$article = $row['article'] ?? null;
		$price   = $row['price'] ?? null;
		$item    = $row['item'] ?? null;

		if ( ! is_string( $article ) || '' === $article || ! is_string( $price ) || strlen( $price ) > 64 || ! preg_match( '/^\d+(?:\.\d+)?$/D', $price ) || ! is_array( $item ) ) {
			throw new \InvalidArgumentException( 'A catalogue file item requires an article, an item snapshot and a decimal price.' );
		}

		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Reject invalid values instead of repairing the adapter snapshot.
			return json_encode( $item, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $error ) {
			throw new \InvalidArgumentException( 'The catalogue item snapshot is invalid.', 0, $error );
		}
	}

	/**
	 * Deletes one bounded batch of the account's stored items.
	 *
	 * @since 2.1.56
	 *
	 * @param int $account_id Account id.
	 * @param int $limit      Maximum rows to remove.
	 * @return int Rows deleted.
	 */
	public function delete_account( int $account_id, int $limit ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Deleting a bounded batch for one account.
		$result = $this->db->query( $this->db->prepare( 'DELETE FROM %i WHERE account_id = %d LIMIT %d', $this->table, $account_id, $limit ) );
		if ( false === $result ) {
			throw new Persistence_Exception( 'Could not delete the catalogue file items.' );
		}

		return $result;
	}

	/**
	 * Reads one page of stored items in stable order.
	 *
	 * @since 2.1.56
	 *
	 * @param int $account_id Account id.
	 * @param int $after      Last processed row id.
	 * @param int $limit      Maximum rows to read.
	 * @return array<int,array<string,string|null>>
	 */
	public function page( int $account_id, int $after, int $limit ): array {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Table name comes from the framework schema.
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT * FROM {$this->table} WHERE account_id = %d AND id > %d ORDER BY id LIMIT %d",
				$account_id,
				$after,
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL

		if ( '' !== $this->db->last_error || ! is_array( $rows ) ) {
			throw new Persistence_Exception( 'Could not read the catalogue file items.' );
		}

		return $rows;
	}

	/**
	 * Finds a removed position by listing number first, then by exact article.
	 *
	 * @since 2.1.57
	 *
	 * @param int    $account_id Account id.
	 * @param string $listing_id Remote listing number, if known.
	 * @param string $article    File Id, if known.
	 * @return array{article:string,listing_id:string,reason:string,removed_at:int,tombstone:bool}|null
	 */
	public function removed( int $account_id, string $listing_id, string $article ): ?array {
		foreach ( [
			'listing_id' => $listing_id,
			'article_hash' => '' === $article ? '' : hash( 'sha256', $article ),
		] as $column => $value ) {
			if ( '' === $value ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Identifiers and values are prepared here.
			$row = $this->db->get_row( $this->db->prepare( "SELECT article, listing_id, removed_reason, removed_at, item = '' AS tombstone FROM %i WHERE account_id = %d AND %i = %s AND removed_at > 0 ORDER BY removed_at DESC, id DESC LIMIT 1", $this->table, $account_id, $column, $value ), ARRAY_A );
			if ( '' !== $this->db->last_error ) {
				throw new Persistence_Exception( 'Could not read the removed catalogue file item.' );
			}
			if ( is_array( $row ) ) {
				return [
					'article'    => (string) $row['article'],
					'listing_id' => (string) $row['listing_id'],
					'reason'     => (string) $row['removed_reason'],
					'removed_at' => (int) $row['removed_at'],
					'tombstone'  => (bool) $row['tombstone'],
				];
			}
		}

		return null;
	}

	/**
	 * Lists a bounded page of dated closures that are still carried in the file.
	 *
	 * @since 2.1.57
	 *
	 * @param int $account_id Account id.
	 * @return array<int,array{article:string,removed_reason:string}>
	 */
	public function pending_closures( int $account_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Read directly from the account's feed state.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT article, removed_reason FROM %i WHERE account_id = %d AND removed_at > 0 AND item <> '' ORDER BY id LIMIT 100", $this->table, $account_id ), ARRAY_A );
		if ( '' !== $this->db->last_error || ! is_array( $rows ) ) {
			throw new Persistence_Exception( 'Could not read the pending catalogue closures.' );
		}

		return $rows;
	}

	/**
	 * Checks whether a shop event can affect a current position.
	 *
	 * @since 2.1.57
	 *
	 * @param int $link_id Offer link id.
	 * @return bool Whether a catalogue position exists.
	 */
	public function is_managed( int $link_id ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Read directly from feed state.
		$managed = $this->db->get_var( $this->db->prepare( 'SELECT 1 FROM %i WHERE link_id = %d LIMIT 1', $this->table, $link_id ) );
		if ( '' !== $this->db->last_error ) {
			throw new Persistence_Exception( 'Could not read the managed catalogue position.' );
		}

		return '1' === (string) $managed;
	}

	/**
	 * Records the observed lifecycle state while the builder holds its lock.
	 *
	 * @since 2.1.57
	 *
	 * @param array<string,string|null> $row     Observed row, used to fence a concurrent detach.
	 * @param array<string,int|string>  $changes Changed fields.
	 * @return bool Whether the row still has the observed link.
	 */
	public function change( array $row, array $changes ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- This state cannot come from cache.
		$result = $this->db->update(
			$this->table,
			$changes,
			[
				'id' => (int) $row['id'],
				'link_id' => (int) $row['link_id'],
			]
		);
		if ( false === $result ) {
			throw new Persistence_Exception( 'Could not change the catalogue file item.' );
		}

		return $result > 0;
	}

	/**
	 * Keeps the listing identity inside the link retirement transaction, before its remote ids are erased.
	 *
	 * @since 2.1.57
	 *
	 * @param int    $link_id    Link being retired.
	 * @param string $ids_table  Remote ids table.
	 * @param string $id_name    Adapter's listing id name.
	 * @param string $reason     Permanent removal reason.
	 * @return void
	 */
	public function disconnect( int $link_id, string $ids_table, string $id_name, string $reason ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- All values and identifiers are prepared here.
		$result = $this->db->query( $this->db->prepare( 'UPDATE %i AS f LEFT JOIN %i AS r ON r.link_id = f.link_id AND r.id_name = %s SET f.link_id = 0, f.listing_id = COALESCE(r.id_value, f.listing_id), f.removed_at = IF(f.removed_at = 0, %d, f.removed_at), f.removed_reason = %s WHERE f.link_id = %d', $this->table, $ids_table, $id_name, time(), $reason, $link_id ) );
		if ( false === $result ) {
			throw new Persistence_Exception( 'Could not retain the catalogue listing identity.' );
		}
	}

	/**
	 * Discards the snapshot after an authoritative inactive observation of this removal.
	 *
	 * @since 2.1.57
	 *
	 * @param int    $account_id  Account id.
	 * @param string $article     Exact file Id.
	 * @param string $listing_id  Known listing number, otherwise empty.
	 * @param int    $observed_at Time of the marketplace observation.
	 * @return void
	 */
	public function confirm_closed( int $account_id, string $article, string $listing_id, int $observed_at ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- All values and identifiers are prepared here.
		$result = $this->db->query( $this->db->prepare( "UPDATE %i SET item = '', price = '', listing_id = IF(%s = '', listing_id, %s) WHERE account_id = %d AND article_hash = %s AND removed_at > 0 AND removed_at < %d AND (listing_id = '' OR %s = '' OR listing_id = %s)", $this->table, $listing_id, $listing_id, $account_id, hash( 'sha256', $article ), $observed_at, $listing_id, $listing_id ) );
		if ( false === $result ) {
			throw new Persistence_Exception( 'Could not record the catalogue closure report.' );
		}
	}

	/**
	 * Starts the cleanup clock for dated closures in a successfully published file.
	 *
	 * @since 2.1.57
	 *
	 * @param int $account_id Account id.
	 * @param int $marker     Negative build marker that tagged the rendered closures.
	 * @return void
	 */
	public function closures_published( int $account_id, int $marker ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Only the closures rendered by this build are stamped.
		$result = $this->db->query( $this->db->prepare( 'UPDATE %i SET closed_at = %d WHERE account_id = %d AND closed_at = %d', $this->table, time(), $account_id, $marker ) );
		if ( false === $result ) {
			throw new Persistence_Exception( 'Could not record when the catalogue closures were published.' );
		}
	}
}
