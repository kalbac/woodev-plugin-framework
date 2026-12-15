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
			ON DUPLICATE KEY UPDATE link_id = VALUES(link_id), item = VALUES(item), price = VALUES(price)",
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
	 * @return array<int,array{id:string,item:string,price:string}>
	 */
	public function page( int $account_id, int $after, int $limit ): array {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Table name comes from the framework schema.
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT id, item, price FROM {$this->table} WHERE account_id = %d AND id > %d ORDER BY id LIMIT %d",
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
}
