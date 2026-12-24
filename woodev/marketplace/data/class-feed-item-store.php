<?php
/**
 * Stored catalogue file items.
 *
 * @package Woodev\Framework\Marketplace\Data
 */

namespace Woodev\Framework\Marketplace\Data;

use Woodev\Framework\Marketplace\Account\Account;
use Woodev\Framework\Marketplace\Feed\Feed_Lifecycle;
use Woodev\Framework\Marketplace\Feed\Feed_References;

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
	 * @param callable                       $hold         Renews the export claim immediately before writing.
	 * @param array<int,true>                $local_drafts Link IDs eligible for positive draft-only evidence on first insert.
	 * @return void
	 */
	public function put( int $account_id, array $items, callable $hold, array $local_drafts = [] ): void {
		if ( [] === $items ) {
			return;
		}

		$values = [];
		$args   = [];

		foreach ( $items as $link_id => $row ) {
			$item    = self::encode_item( $row );
			$article = $row['article'];

			$values[] = '(%d, %d, %s, %s, %s, %s, %s, %d)';
			array_push( $args, $account_id, $link_id, hash( 'sha256', $article ), $article, $item, $row['price'], $row['asset_revision'] ?? '', (int) isset( $local_drafts[ $link_id ] ) );
		}

		$tuples = implode( ', ', $values );
		$hold();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- The table and placeholder tuples are generated here. Every value is prepared.
		$result = $this->db->query(
			$this->db->prepare(
				"INSERT INTO {$this->table} (account_id, link_id, article_hash, article, item, price, asset_revision, draft_only) VALUES {$tuples}
			ON DUPLICATE KEY UPDATE
				draft_only = LEAST(draft_only, VALUES(draft_only)),
				first_served_at = IF(link_id <> VALUES(link_id) OR BINARY item <> BINARY VALUES(item) OR BINARY price <> BINARY VALUES(price) OR removed_at <> 0, 0, first_served_at),
				offer_version = offer_version + IF(link_id <> VALUES(link_id) OR BINARY item <> BINARY VALUES(item) OR BINARY price <> BINARY VALUES(price) OR removed_at <> 0, 1, 0),
				listing_id = IF(link_id = VALUES(link_id), listing_id, ''),
				link_id = VALUES(link_id), item = VALUES(item), price = VALUES(price), asset_revision = VALUES(asset_revision), removed_at = 0, removed_reason = '', closed_at = 0, closure_published_at = 0, return_error = NULL, refresh_error = NULL",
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

		if ( ! is_string( $article ) || '' === $article || ! self::valid_price( $price ) || ! is_array( $item ) ) {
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
	 * Checks the positive decimal format used in stored file items.
	 *
	 * @since 2.1.57
	 * @param mixed $price Price from the calculation or the adapter.
	 * @return bool
	 */
	public static function valid_price( $price ): bool {
		return is_string( $price ) && strlen( $price ) <= 64 && 1 === preg_match( '/^\d+(?:\.\d+)?$/D', $price ) && false !== strpbrk( $price, '123456789' );
	}

	/**
	 * Reads managed rows for snapshot refresh. Narrow product edits only visit that product and its variations.
	 *
	 * @since 2.1.57
	 * @param int                  $account_id Account id.
	 * @param string               $link_table Link table for the same adapter.
	 * @param int                  $after      Last processed item id.
	 * @param int                  $limit      Maximum rows to read.
	 * @param int[]                $products   Product ids, or an empty list for the entire account.
	 * @param Feed_References|null $refs Opt-in attachment index.
	 * @param int[]|null           $attachments Narrow attachment scope, or null when other sources also need a page.
	 * @return array<int,array{id:string,link_id:string,article:string,item:string,price:string,refresh_error:string|null,asset_revision:string,asset_dirty:string}>
	 */
	public function refresh_page( int $account_id, string $link_table, int $after, int $limit, array $products, ?Feed_References $refs = null, ?array $attachments = null ): array {
		$filters = [];
		$args    = [ $this->table, $link_table, $account_id, $after ];
		if ( [] !== $products ) {
			$ids    = implode( ', ', array_fill( 0, count( $products ), '%d' ) );
			$filters[] = "link.wc_product_id IN ({$ids}) OR link.wc_parent_id IN ({$ids})";
			$args   = array_merge( $args, $products, $products );
		}
		$dirty = null === $refs ? '0' : $refs->dirty_sql( $account_id, $attachments ?? [] );
		if ( null !== $attachments ) {
			$filters[] = $dirty;
		}
		$filter = [] === $filters ? '' : ' AND (' . implode( ' OR ', $filters ) . ')';
		$args[] = $limit;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Identifiers and all values are prepared. The filter contains placeholders only.
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT feed.id, feed.link_id, feed.article, feed.item, feed.price, feed.refresh_error, feed.asset_revision, {$dirty} AS asset_dirty FROM %i AS feed
				INNER JOIN %i AS link ON link.link_id = feed.link_id AND link.account_id = feed.account_id
				WHERE feed.account_id = %d AND feed.id > %d AND feed.removed_at = 0 AND feed.item <> ''{$filter} ORDER BY feed.id LIMIT %d",
				$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL

		if ( '' !== $this->db->last_error || ! is_array( $rows ) ) {
			throw new Persistence_Exception( 'Could not read the catalogue file items for refresh.' );
		}

		return $rows;
	}

	/**
	 * Replaces successful parts of an existing snapshot. Never inserts or restores a removed item.
	 *
	 * @since 2.1.57
	 * @param int         $account_id Account id.
	 * @param int         $id         Item row id.
	 * @param int         $link_id    Link that owned the snapshot when read.
	 * @param string      $article    Its frozen article.
	 * @param string|null $item       Encoded content or null to retain the last good content.
	 * @param string|null $price      Valid price or null to retain the last good price.
	 * @param string|null $error      Last failure, or null after a successful refresh.
	 * @param string|null $revision   Prepared snapshot reference revision.
	 * @return void
	 */
	public function refresh( int $account_id, int $id, int $link_id, string $article, ?string $item, ?string $price, ?string $error, ?string $revision = null ): void {
		if ( null !== $price && ! self::valid_price( $price ) ) {
			throw new \InvalidArgumentException( 'A catalogue file item requires a positive decimal price.' );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Guard the row inspected by refresh against a concurrent retirement.
		$result = $this->db->query(
			$this->db->prepare(
				"UPDATE %i
				SET first_served_at = IF(BINARY COALESCE(NULLIF(%s, ''), item) <> BINARY item OR BINARY COALESCE(NULLIF(%s, ''), price) <> BINARY price, 0, first_served_at),
				offer_version = offer_version + IF(BINARY COALESCE(NULLIF(%s, ''), item) <> BINARY item OR BINARY COALESCE(NULLIF(%s, ''), price) <> BINARY price, 1, 0),
				item = COALESCE(NULLIF(%s, ''), item), price = COALESCE(NULLIF(%s, ''), price), refresh_error = NULLIF(%s, ''), asset_revision = COALESCE(NULLIF(%s, ''), asset_revision)
				WHERE account_id = %d AND id = %d AND link_id = %d AND article_hash = %s AND removed_at = 0 AND item <> ''",
				$this->table,
				$item ?? '',
				$price ?? '',
				$item ?? '',
				$price ?? '',
				$item ?? '',
				$price ?? '',
				$error ?? '',
				$revision ?? '',
				$account_id,
				$id,
				$link_id,
				hash( 'sha256', $article )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
		if ( false === $result ) {
			throw new Persistence_Exception( 'Could not refresh the catalogue file item.' );
		}
	}

	/**
	 * Returns local rebuild failures for the current articles of a page of links.
	 *
	 * @since 2.1.57
	 * @param array<int,string> $articles Current articles keyed by link id.
	 * @return array<int,string>
	 */
	public function errors( array $articles ): array {
		if ( [] === $articles ) {
			return [];
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- The list contains placeholders only.
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT link_id, article, refresh_error FROM %i WHERE removed_at = 0 AND item <> '' AND refresh_error IS NOT NULL AND link_id IN (" . implode( ', ', array_fill( 0, count( $articles ), '%d' ) ) . ')',
				array_merge( [ $this->table ], array_keys( $articles ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL

		$errors = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$link_id = (int) $row['link_id'];
			if ( $articles[ $link_id ] === $row['article'] ) {
				$errors[ $link_id ] = (string) $row['refresh_error'];
			}
		}

		return $errors;
	}

	/**
	 * Returns a prepared SQL condition for the catalogue error of the current offer, aliased as l.
	 *
	 * @since 2.1.57
	 * @return string
	 */
	public function offer_has_error(): string {
		return $this->db->prepare(
			"EXISTS (SELECT 1 FROM %i AS f WHERE f.account_id = l.account_id AND f.link_id = l.link_id AND f.article_hash = SHA2(l.offer_id, 256) AND f.removed_at = 0 AND f.item <> '' AND f.refresh_error IS NOT NULL AND f.refresh_error <> '')",
			$this->table
		);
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
				"SELECT id, item, price, removed_at, asset_revision, offer_version FROM {$this->table} WHERE account_id = %d AND id > %d ORDER BY id LIMIT %d",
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
	 * Reads shop eligibility without populating WordPress's post or term caches.
	 *
	 * @since 2.1.57
	 *
	 * @param Account  $account        Feed account and its exclusion list.
	 * @param int      $after          Keyset cursor.
	 * @param int      $limit          Page size.
	 * @param string[] $link_source    Links table, ids table and the adapter's listing id name.
	 * @param int      $product_id     Optional product or parent to reconcile.
	 * @param bool     $new_exclusions Limit to included positions now excluded by category.
	 * @return array<int,array<string,string|null>>
	 */
	public function shop_page( Account $account, int $after, int $limit, array $link_source, int $product_id = 0, bool $new_exclusions = false ): array {
		$excluded = array_values( array_unique( array_map( 'intval', (array) $account->setting( Feed_Lifecycle::EXCLUDED_CATEGORIES, [] ) ) ) );
		if ( $new_exclusions && [] === $excluded ) {
			return [];
		}

		$category = '0';
		$args     = [];
		if ( [] !== $excluded ) {
			$category = 'EXISTS (SELECT 1 FROM %i AS rel JOIN %i AS tax ON tax.term_taxonomy_id = rel.term_taxonomy_id
				WHERE rel.object_id = IF(l.wc_parent_id = 0, l.wc_product_id, l.wc_parent_id)
				AND tax.taxonomy = \'product_cat\' AND tax.term_id IN (' . implode( ', ', array_fill( 0, count( $excluded ), '%d' ) ) . '))';
			$args = array_merge( [ $this->db->term_relationships, $this->db->term_taxonomy ], $excluded );
		}

		$args = array_merge( $args, [ $this->table, $link_source[0], $this->db->posts, $this->db->posts, $link_source[1], $link_source[2], $account->id(), $after ] );
		$product = '';
		if ( $product_id > 0 ) {
			$product = ' AND (l.wc_product_id = %d OR l.wc_parent_id = %d)';
			array_push( $args, $product_id, $product_id );
		}
		$filter = $new_exclusions ? " HAVING reason = 'category_excluded' AND removed_at = 0" : '';
		$args[] = $limit;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders -- Dynamic fragments are fixed SQL or generated placeholders.
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT f.id, f.link_id, f.offer_version, f.removed_at, f.removed_reason, f.listing_id, f.return_error, f.item = '' AS tombstone,
					l.link_id AS owned_link, r.id_value AS remote_listing,
					CASE
						WHEN l.link_id IS NULL THEN NULL
						WHEN p.ID IS NULL OR (l.wc_parent_id > 0 AND parent.ID IS NULL) THEN 'deleted'
						WHEN p.post_status <> 'publish' OR (l.wc_parent_id > 0 AND parent.post_status <> 'publish') THEN 'unpublished'
						WHEN {$category} THEN 'category_excluded'
						ELSE ''
					END AS reason
				FROM %i AS f
				LEFT JOIN %i AS l ON l.link_id = f.link_id AND l.account_id = f.account_id AND BINARY l.offer_id = BINARY f.article
				LEFT JOIN %i AS p ON p.ID = l.wc_product_id
				LEFT JOIN %i AS parent ON parent.ID = l.wc_parent_id
				LEFT JOIN %i AS r ON r.link_id = l.link_id AND r.id_name = %s
				WHERE f.account_id = %d AND f.id > %d AND f.link_id > 0{$product}{$filter}
				ORDER BY f.id LIMIT %d",
				$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders
		if ( '' !== $this->db->last_error || ! is_array( $rows ) ) {
			throw new Persistence_Exception( 'Could not read shop eligibility for the catalogue.' );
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
		$row = $this->lookup( $account_id, $listing_id, $article );
		if ( null === $row || 0 === (int) $row['removed_at'] ) {
			return null;
		}

		return [
			'article'    => (string) $row['article'],
			'listing_id' => (string) $row['listing_id'],
			'reason'     => (string) $row['removed_reason'],
			'removed_at' => (int) $row['removed_at'],
			'tombstone'  => (bool) $row['tombstone'],
		];
	}

	/**
	 * Resolves the number before the article, even when the listing is still active.
	 *
	 * @param int    $account_id Account id.
	 * @param string $listing_id Listing number.
	 * @param string $article    File Id.
	 * @return array<string,string>|null
	 */
	private function lookup( int $account_id, string $listing_id, string $article ): ?array {
		foreach ( [
			'listing_id'   => $listing_id,
			'article_hash' => '' === $article ? '' : hash( 'sha256', $article ),
		] as $column => $value ) {
			if ( '' === $value ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Identifiers and values are prepared here.
			$row = $this->db->get_row( $this->db->prepare( "SELECT id, article, listing_id, removed_reason, removed_at, item = '' AS tombstone FROM %i WHERE account_id = %d AND %i = %s ORDER BY (removed_at = 0) DESC, removed_at DESC, id DESC LIMIT 1", $this->table, $account_id, $column, $value ), ARRAY_A );
			if ( '' !== $this->db->last_error ) {
				throw new Persistence_Exception( 'Could not read the catalogue position.' );
			}
			if ( is_array( $row ) ) {
				$known = (string) $row['listing_id'];
				return '' === $listing_id || '' === $known || $listing_id === $known ? $row : null;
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
		if ( $link_id <= 0 ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Read directly from feed state.
		$managed = $this->db->get_var( $this->db->prepare( 'SELECT 1 FROM %i WHERE link_id = %d LIMIT 1', $this->table, $link_id ) );
		if ( '' !== $this->db->last_error ) {
			throw new Persistence_Exception( 'Could not read the managed catalogue position.' );
		}

		return '1' === (string) $managed;
	}

	/**
	 * Reads the admission of this exact linked offer.
	 *
	 * @since 2.1.67
	 *
	 * @param Link_Record $link Current offer.
	 * @return bool Whether a snapshot was stored under this account, link and article.
	 */
	public function has_admission( Link_Record $link ): bool {
		$article = $link->offer_id();
		if ( null === $article || '' === $article ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Read directly from feed state.
		$found = $this->db->get_var( $this->db->prepare( 'SELECT 1 FROM %i WHERE account_id = %d AND link_id = %d AND article_hash = %s LIMIT 1', $this->table, $link->account_id(), $link->link_id(), hash( 'sha256', $article ) ) );
		if ( '' !== $this->db->last_error ) {
			throw new Persistence_Exception( 'Could not read the catalogue admission.' );
		}
		return '1' === (string) $found;
	}

	/**
	 * Prepared SQL condition for the admission of the current offer, aliased as l.
	 *
	 * @since 2.1.67
	 *
	 * @return string
	 */
	public function offer_has_admission(): string {
		return $this->db->prepare(
			'EXISTS (SELECT 1 FROM %i AS f WHERE f.account_id = l.account_id AND f.link_id = l.link_id AND f.article_hash = SHA2(l.offer_id, 256))',
			$this->table
		);
	}

	/**
	 * Records the observed lifecycle state while the builder holds its lock.
	 *
	 * @since 2.1.57
	 *
	 * @param array<string,string|null>     $row     Observed row, used to fence a concurrent detach.
	 * @param array<string,int|string|null> $changes Changed fields.
	 * @return bool Whether the row still has the observed link.
	 */
	public function change( array $row, array $changes ): bool {
		if ( ! empty( $changes['listing_id'] ) || isset( $changes['link_id'] ) ) {
			// A lifecycle observation without the original link is weaker than a transactional detach.
			$changes['draft_only'] = 0;
		}
		if ( isset( $changes['item'] ) || isset( $changes['price'] ) || isset( $changes['removed_at'] )
			|| ( isset( $changes['link_id'] ) && (int) $row['link_id'] !== (int) $changes['link_id'] ) ) {
			$changes['offer_version'] = (int) $row['offer_version'] + 1;
			$changes['first_served_at'] = 0;
			$changes['closure_published_at'] = 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- This state cannot come from cache.
		$result = $this->db->update(
			$this->table,
			$changes,
			[
				'id' => (int) $row['id'],
				'link_id' => (int) $row['link_id'],
				'offer_version' => (int) $row['offer_version'],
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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own tables.
		$result = $this->db->query(
			$this->db->prepare(
				"UPDATE %i AS f LEFT JOIN %i AS r ON r.link_id = f.link_id AND r.id_name = %s
				SET f.offer_version = f.offer_version + 1, f.first_served_at = 0, f.closure_published_at = 0, f.link_id = 0, f.listing_id = COALESCE(r.id_value, f.listing_id),
					f.draft_only = IF(f.draft_only = 1 AND EXISTS (SELECT 1 FROM %i AS known WHERE known.link_id = %d AND known.id_value <> ''), 0, f.draft_only),
					f.removed_at = IF(f.removed_at = 0, %d, f.removed_at), f.removed_reason = %s
				WHERE f.link_id = %d",
				$this->table,
				$ids_table,
				$id_name,
				$ids_table,
				$link_id,
				time(),
				$reason,
				$link_id
			)
		);
		if ( false === $result ) {
			throw new Persistence_Exception( 'Could not retain the catalogue listing identity.' );
		}
	}

	/**
	 * Discards withdrawn local drafts under the account build lock.
	 *
	 * An existing/unknown row defaults to draft_only = 0. Published membership
	 * clears that fact before the bearer address can serve the generation.
	 *
	 * @internal
	 * @since 2.1.67
	 * @param int      $account_id Account id.
	 * @param string[] $link_source Link and remote identifier tables.
	 * @return void
	 */
	public function discard_withdrawn_drafts( int $account_id, array $link_source ): void {
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- One bounded batch. Identifiers and values are prepared here.
			$result = $this->db->query(
				$this->db->prepare(
					"UPDATE %i SET item = '', price = '', asset_revision = '', closed_at = 0, closure_published_at = 0, offer_version = offer_version + 1, first_served_at = 0
					WHERE account_id = %d AND draft_only = 1 AND removed_at > 0 AND item <> '' AND listing_id = '' AND closed_at <= 0
					AND (link_id = 0 OR EXISTS (
						SELECT 1 FROM %i AS l WHERE l.link_id = %i.link_id AND l.account_id = %i.account_id AND BINARY l.offer_id = BINARY %i.article
						AND l.is_created = 0 AND COALESCE(l.feed_previous_state, l.card_state) = %s
						AND NOT EXISTS (SELECT 1 FROM %i AS remote WHERE remote.link_id = l.link_id AND remote.id_value <> '')
					)) ORDER BY id LIMIT 1000",
					$this->table,
					$account_id,
					$link_source[0],
					$this->table,
					$this->table,
					$this->table,
					Link_Record::STATE_UNLINKED,
					$link_source[1]
				)
			);
			if ( false === $result ) {
				throw new Persistence_Exception( 'Could not discard the withdrawn local catalogue drafts.' );
			}
		} while ( 1000 === $result );
	}

	/**
	 * Reads proof for the current withdrawn snapshot by its exact account and article.
	 *
	 * @internal
	 * @since 2.1.69
	 * @param int    $account_id Account id.
	 * @param string $article    Exact file Id.
	 * @return array{account_id:int,article:string,listing_id:string,offer_version:int,published_at:int}|null
	 */
	public function published_closure( int $account_id, string $article ): ?array {
		if ( '' === $article ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- The publication stamp belongs to the selected version.
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT article, listing_id, offer_version, closure_published_at FROM %i
				WHERE account_id = %d AND article_hash = %s AND BINARY article = %s
				AND removed_at > 0 AND closed_at > 0 AND closure_published_at > 0 AND item <> ''",
				$this->table,
				$account_id,
				hash( 'sha256', $article ),
				$article
			),
			ARRAY_A
		);
		if ( '' !== $this->db->last_error ) {
			throw new Persistence_Exception( 'Could not read the published catalogue closure.' );
		}
		if ( ! is_array( $row ) ) {
			return null;
		}

		return [
			'account_id'    => $account_id,
			'article'       => (string) $row['article'],
			'listing_id'    => (string) $row['listing_id'],
			'offer_version' => (int) $row['offer_version'],
			'published_at'  => (int) $row['closure_published_at'],
		];
	}

	/**
	 * Discards the snapshot after an authoritative inactive observation of this removal.
	 *
	 * @since 2.1.57
	 *
	 * @param int      $account_id    Account id.
	 * @param string   $article       Exact file Id, or empty when using the listing number alone.
	 * @param string   $listing_id    Exact listing number, or empty when using the file Id alone.
	 * @param int      $observed_at   Time of the marketplace observation.
	 * @param int|null $offer_version Exact published closure version from the evidence. Omission leaves the row unchanged.
	 * @return bool Whether a published closure was settled.
	 */
	public function confirm_closed( int $account_id, string $article, string $listing_id, int $observed_at, ?int $offer_version = null ): bool {
		if ( null === $offer_version || $offer_version < 1 ) {
			return false;
		}
		$row = $this->lookup( $account_id, '' === $article ? $listing_id : '', $article );
		if ( null === $row ) {
			return false;
		}

		// Offer versions are per row. A shared listing number needs the article to disambiguate it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- All values and identifiers are prepared here.
		$result = $this->db->query(
			$this->db->prepare(
				"UPDATE %i AS candidate
				LEFT JOIN %i AS other ON BINARY %s = '' AND other.account_id = candidate.account_id AND other.listing_id = candidate.listing_id
					AND BINARY other.listing_id = BINARY candidate.listing_id AND other.id <> candidate.id
				SET candidate.item = '', candidate.price = '', candidate.offer_version = candidate.offer_version + 1,
					candidate.first_served_at = 0, candidate.closure_published_at = 0
				WHERE candidate.id = %d AND candidate.offer_version = %d AND other.id IS NULL
				AND candidate.removed_at > 0 AND candidate.removed_at < %d AND candidate.closed_at > 0 AND candidate.closed_at < %d
				AND candidate.closure_published_at > 0 AND candidate.closure_published_at < %d AND candidate.item <> ''
				AND (BINARY %s = '' OR BINARY candidate.article = %s) AND (BINARY %s = '' OR BINARY candidate.listing_id = %s)",
				$this->table,
				$this->table,
				$article,
				(int) $row['id'],
				$offer_version,
				$observed_at,
				$observed_at,
				$observed_at,
				$article,
				$article,
				$listing_id,
				$listing_id
			)
		);
		if ( false === $result ) {
			throw new Persistence_Exception( 'Could not record the catalogue closure report.' );
		}
		return $result > 0;
	}

	/**
	 * Discards expired snapshots and tags the unpublished closures for the next complete build.
	 *
	 * @since 2.1.57
	 *
	 * @param int $account_id Account id.
	 * @param int $marker     Negative build marker.
	 * @return void
	 */
	public function prepare_closures( int $account_id, int $marker ): void {
		$cutoff = time() - 30 * DAY_IN_SECONDS;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- One bounded batch of withdrawn snapshots.
			$changed = $this->db->query(
				$this->db->prepare(
					"UPDATE %i
				SET offer_version = offer_version + IF(closed_at BETWEEN 1 AND %d, 1, 0),
					first_served_at = IF(closed_at BETWEEN 1 AND %d, 0, first_served_at),
					item = IF(closed_at BETWEEN 1 AND %d, '', item), price = IF(closed_at BETWEEN 1 AND %d, '', price),
					closure_published_at = IF(closed_at BETWEEN 1 AND %d, 0, %d), closed_at = IF(closed_at > 0, closed_at, %d)
				WHERE account_id = %d AND removed_at > 0 AND item <> ''
				AND ((closure_published_at <= 0 AND closure_published_at <> %d) OR closed_at BETWEEN 1 AND %d)
				ORDER BY id LIMIT 1000",
					$this->table,
					$cutoff,
					$cutoff,
					$cutoff,
					$cutoff,
					$cutoff,
					$marker,
					$marker,
					$account_id,
					$marker,
					$cutoff
				)
			);
			if ( false === $changed ) {
				throw new Persistence_Exception( 'Could not prepare the catalogue closures.' );
			}
		} while ( 1000 === $changed );
	}

	/**
	 * Records publication of the marked closure versions and starts their cleanup clock.
	 * Version changes clear the marker, including transactional detach outside the build lock.
	 *
	 * @since 2.1.57
	 *
	 * @param int $account_id Account id.
	 * @param int $marker     Negative build marker that tagged the rendered closures.
	 * @return void
	 */
	public function closures_published( int $account_id, int $marker ): void {
		$published_at = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Only closures marked by this build are stamped.
		$result = $this->db->query(
			$this->db->prepare(
				'UPDATE %i SET closed_at = IF(closed_at = %d, %d, closed_at), closure_published_at = IF(closure_published_at = %d, %d, closure_published_at)
				WHERE account_id = %d AND (closed_at = %d OR closure_published_at = %d)',
				$this->table,
				$marker,
				$published_at,
				$marker,
				$published_at,
				$account_id,
				$marker,
				$marker
			)
		);
		if ( false === $result ) {
			throw new Persistence_Exception( 'Could not record when the catalogue closures were published.' );
		}
	}
}
