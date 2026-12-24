<?php
/**
 * Indexed feed attachment and generated asset references.
 *
 * @package Woodev\Framework\Marketplace\Feed
 */

namespace Woodev\Framework\Marketplace\Feed;

use Woodev\Framework\Marketplace\Data\Persistence_Exception;

defined( 'ABSPATH' ) || exit;

/**
 * Snapshot references become live when the item writes their revision in the same statement as its payload.
 *
 * @internal
 * @since 2.1.59
 */
final class Feed_References {
	private \wpdb $db;

	private string $table;

	private string $items;

	/**
	 * @since 2.1.59
	 * @param \wpdb  $db    Connection.
	 * @param string $table Reference table.
	 * @param string $items Item table.
	 */
	public function __construct( \wpdb $db, string $table, string $items ) {
		$this->db    = $db;
		$this->table = $table;
		$this->items = $items;
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Owned tables require fresh reads. Identifiers and values are prepared here.

	/**
	 * Reads the database clock before loading media. An overlapping edit leaves an actionable dirty reference.
	 *
	 * @since 2.1.59
	 * @return int Timestamp in microseconds.
	 */
	public function observation(): int {
		return (int) $this->scalar( 'SELECT FLOOR(UNIX_TIMESTAMP(NOW(6)) * 1000000)' );
	}

	/**
	 * Records the event before looking for affected accounts, including when a first snapshot is in flight.
	 *
	 * @since 2.1.59
	 * @param int $attachment_id Attachment id.
	 * @return int[] Accounts with affected active items.
	 */
	public function signal( int $attachment_id ): array {
		$this->write( 0, 'event', '', [ (string) $attachment_id ], $this->observation() );
		return array_map(
			'intval',
			$this->column(
				$this->db->prepare(
					"SELECT DISTINCT s.account_id FROM %i AS r
					JOIN %i AS s ON s.account_id = r.account_id AND s.asset_revision = r.owner
					WHERE r.kind = 'attachment' AND r.ref = %s AND s.removed_at = 0 AND s.item <> ''",
					$this->table,
					$this->items,
					(string) $attachment_id
				)
			)
		);
	}

	/**
	 * Creates the prepared snapshot references. The caller publishes the returned revision with the item.
	 *
	 * @since 2.1.59
	 * @param int                                            $account_id Account id.
	 * @param array{attachment_ids:int[],asset_ids:string[]} $deps       Validated dependencies.
	 * @param int                                            $observed   Time before media was loaded.
	 * @return string
	 */
	public function snapshot( int $account_id, array $deps, int $observed ): string {
		$revision = bin2hex( random_bytes( 16 ) );
		$this->write( $account_id, 'attachment', $revision, array_map( 'strval', $deps['attachment_ids'] ), $observed );
		$this->write( $account_id, 'snapshot', $revision, $deps['asset_ids'], 0 );
		return $revision;
	}

	/**
	 * Returns a prepared dirty-reference predicate for a feed row aliased as feed.
	 *
	 * @since 2.1.59
	 * @param int   $account_id  Account id.
	 * @param int[] $attachments Optional attachment scope.
	 * @return string
	 */
	public function dirty_sql( int $account_id, array $attachments = [] ): string {
		$scope = [] === $attachments ? '' : ' AND r.ref IN (' . implode( ', ', array_fill( 0, count( $attachments ), '%s' ) ) . ')';
		return $this->db->prepare(
			"feed.asset_revision IN (SELECT r.owner FROM %i AS r
			JOIN %i AS e ON e.account_id = 0 AND e.kind = 'event' AND e.owner = '' AND e.ref = r.ref
			WHERE r.account_id = %d AND r.kind = 'attachment' AND e.stamp > r.stamp{$scope})",
			array_merge( [ $this->table, $this->table, $account_id ], $attachments )
		);
	}

	/**
	 * Finds durable dirty dependencies after a raced first commit, or a scheduler interruption.
	 *
	 * @since 2.1.59
	 * @param int    $account_id Account id.
	 * @param string $link_table Link table for the same adapter.
	 * @return bool
	 */
	public function has_dirty( int $account_id, string $link_table ): bool {
		return null !== $this->scalar(
			$this->db->prepare(
				"SELECT 1 FROM %i AS feed JOIN %i AS link ON link.link_id = feed.link_id AND link.account_id = feed.account_id
				WHERE feed.account_id = %d AND feed.removed_at = 0 AND feed.item <> '' AND " . $this->dirty_sql( $account_id ) . ' LIMIT 1',
				$this->items,
				$link_table,
				$account_id
			)
		);
	}

	/**
	 * A failed rebuild consumed the observed edit, while newer edits remain dirty.
	 *
	 * @since 2.1.59
	 * @param int    $account_id Account id.
	 * @param string $revision   Last good revision.
	 * @param int    $observed   Time before rebuilding.
	 * @return void
	 */
	public function acknowledge( int $account_id, string $revision, int $observed ): void {
		$this->query( $this->db->prepare( "UPDATE %i SET stamp = GREATEST(stamp, %d) WHERE account_id = %d AND kind = 'attachment' AND owner = %s", $this->table, $observed, $account_id, $revision ) );
	}

	/**
	 * Copies the references of the exact snapshots just rendered into the generation's manifest.
	 *
	 * @since 2.1.59
	 * @param int      $account_id Account id.
	 * @param string   $generation Build generation.
	 * @param string[] $revisions  Snapshot revisions from one bounded builder page.
	 * @return void
	 */
	public function include_snapshots( int $account_id, string $generation, array $revisions ): void {
		if ( [] === $revisions ) {
			return;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $revisions ), '%s' ) );
		$this->query(
			$this->db->prepare(
				"INSERT IGNORE INTO %i (account_id, kind, owner, ref, stamp)
				SELECT account_id, 'build', %s, ref, 0 FROM %i
				WHERE account_id = %d AND kind = 'snapshot' AND owner IN ({$placeholders})",
				array_merge( [ $this->table, $generation, $this->table, $account_id ], $revisions )
			)
		);
	}

	/**
	 * Discards membership written after the last durable XML checkpoint.
	 *
	 * @internal
	 * @since 2.1.60
	 * @param int    $account_id Account id.
	 * @param string $generation Draft generation.
	 * @param int    $cursor     Last checkpointed item id.
	 * @return void
	 */
	public function rewind_offers( int $account_id, string $generation, int $cursor ): void {
		$this->query(
			$this->db->prepare(
				"DELETE FROM %i WHERE account_id = %d AND kind = 'offer' AND owner = %s AND ref > %s",
				$this->table,
				$account_id,
				$generation,
				sprintf( '%020d', $cursor )
			)
		);
	}

	/**
	 * Records the versions actually appended in one bounded page.
	 *
	 * @internal
	 * @since 2.1.60
	 * @param int               $account_id Account id.
	 * @param string            $generation Draft generation.
	 * @param array<int,string> $versions   Row id to stored offer version.
	 * @return void
	 */
	public function include_offers( int $account_id, string $generation, array $versions ): void {
		if ( [] === $versions ) {
			return;
		}

		$tuples = implode( ', ', array_fill( 0, count( $versions ), "(%d, 'offer', %s, %s, %s)" ) );
		$args = [ $this->table ];
		foreach ( $versions as $id => $version ) {
			array_push( $args, $account_id, $generation, sprintf( '%020d', $id ), $version );
		}

		$this->query( $this->db->prepare( "INSERT INTO %i (account_id, kind, owner, ref, stamp) VALUES {$tuples}", $args ) );
	}

	/**
	 * Permanently invalidates local-only evidence before making this generation available.
	 *
	 * Membership of an earlier version still counts. The update must succeed
	 * before the file pointer moves, even if a later pointer write needs a retry.
	 *
	 * @internal
	 * @since 2.1.67
	 * @param int    $account_id Account id.
	 * @param string $generation Completed generation.
	 * @return void
	 */
	public function mark_offers_available( int $account_id, string $generation ): void {
		$this->query(
			$this->db->prepare(
				"UPDATE %i AS membership
				STRAIGHT_JOIN %i AS item ON item.id = CAST(membership.ref AS UNSIGNED) AND item.account_id = membership.account_id
				SET item.draft_only = 0
				WHERE membership.account_id = %d AND membership.kind = 'offer' AND membership.owner = %s AND item.draft_only = 1",
				$this->table,
				$this->items,
				$account_id,
				$generation
			)
		);
	}

	/**
	 * Records the first completed GET on an existing generation.
	 *
	 * @internal
	 * @since 2.1.60
	 * @param int    $account_id Account id bound to the open file.
	 * @param string $generation Generation bound to the open file.
	 * @param int    $served_at  Server completion time in Unix seconds.
	 * @return void
	 */
	public function complete_get( int $account_id, string $generation, int $served_at ): void {
		$this->query(
			$this->db->prepare(
				"UPDATE %i SET stamp = %d
				WHERE account_id = %d AND kind = 'served' AND owner = '' AND ref = %s AND (stamp = 0 OR stamp > %d)",
				$this->table,
				$served_at,
				$account_id,
				$generation,
				$served_at
			)
		);
	}

	/**
	 * Reads the current stored offer's first confirmed XML GET.
	 *
	 * @internal
	 * @since 2.1.60
	 * @param int    $account_id Account id.
	 * @param string $article    Exact offer id in the feed.
	 * @return int|null UTC Unix seconds, or null until confirmed.
	 */
	public function first_served_at( int $account_id, string $article ): ?int {
		return $this->version_exposure( $account_id, $article )['first_served_at'] ?? null;
	}

	/**
	 * Reads one served offer incarnation and its receipt in the same statement.
	 *
	 * @internal
	 * @since 2.1.63
	 * @param int    $account_id Account id.
	 * @param string $article    Exact offer id in the feed.
	 * @return array{id:int,version:int,first_served_at:int}|null
	 */
	public function version_exposure( int $account_id, string $article ): ?array {
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT item.id, item.offer_version, item.first_served_at, (
					SELECT MIN(completed.stamp)
					FROM %i AS membership
					JOIN %i AS completed ON completed.account_id = membership.account_id AND completed.kind = 'served'
						AND completed.owner = '' AND completed.ref = membership.owner AND completed.stamp > 0
					WHERE membership.kind = 'offer' AND membership.ref = LPAD(item.id, 20, '0')
						AND membership.account_id = item.account_id AND membership.stamp = item.offer_version
				) AS generation_stamp
				FROM %i AS item
				WHERE item.account_id = %d AND item.article_hash = %s AND BINARY item.article = BINARY %s AND item.item <> ''",
				$this->table,
				$this->table,
				$this->items,
				$account_id,
				hash( 'sha256', $article ),
				$article
			),
			ARRAY_A
		);
		if ( '' !== $this->db->last_error ) {
			throw new Persistence_Exception( 'Could not read the catalogue exposure.' );
		}

		$stamps = array_filter( [ (int) ( $row['first_served_at'] ?? 0 ), (int) ( $row['generation_stamp'] ?? 0 ) ] );
		return [] === $stamps ? null : [
			'id'              => (int) $row['id'],
			'version'         => (int) $row['offer_version'],
			'first_served_at' => min( $stamps ),
		];
	}

	/**
	 * Reserves a file before exposing it, or sets a generation's earliest collection time.
	 *
	 * @since 2.1.59
	 * @param int    $account_id Account id.
	 * @param string $kind       File or generation.
	 * @param string $ref        File id or generation id.
	 * @param int    $until      Unix seconds.
	 * @return void
	 */
	public function reserve( int $account_id, string $kind, string $ref, int $until ): void {
		$this->write( $account_id, $kind, '', [ $ref ], $until );
	}

	/**
	 * Lists expired generation records and unreferenced generated files in bounded batches.
	 *
	 * @since 2.1.59
	 * @param int      $account_id Account id.
	 * @param string   $kind       File, generation or retired generation.
	 * @param string[] $keep       Draft and served generation ids.
	 * @param int      $limit      Maximum records per pass.
	 * @return string[]
	 */
	public function expired( int $account_id, string $kind, array $keep = [], int $limit = 500 ): array {
		$args = [ $this->table, $account_id, $kind, time() ];
		$sql  = "SELECT entry.ref FROM %i AS entry WHERE entry.account_id = %d AND entry.kind = %s AND entry.owner = '' AND entry.stamp <= %d";
		if ( 'file' === $kind ) {
			$sql .= " AND NOT EXISTS (SELECT 1 FROM %i AS r
				JOIN %i AS generation ON generation.account_id = r.account_id AND generation.kind = 'generation' AND generation.owner = '' AND generation.ref = r.owner
				WHERE r.account_id = entry.account_id AND r.kind = 'build' AND r.ref = entry.ref)
				AND NOT EXISTS (SELECT 1 FROM %i AS r JOIN %i AS s ON s.account_id = r.account_id AND s.asset_revision = r.owner
				WHERE r.account_id = entry.account_id AND r.kind = 'snapshot' AND r.ref = entry.ref AND s.item <> '')";
			array_push( $args, $this->table, $this->table, $this->table, $this->items );
		} elseif ( [] !== $keep ) {
			$sql .= ' AND entry.ref NOT IN (' . implode( ', ', array_fill( 0, count( $keep ), '%s' ) ) . ')';
			$args = array_merge( $args, $keep );
		}
		$args[] = $limit;
		return $this->column( $this->db->prepare( $sql . ' ORDER BY entry.stamp, entry.ref LIMIT %d', $args ) );
	}

	/**
	 * Releases a removed XML's liveness pins while retaining its exposure evidence for cleanup.
	 *
	 * @internal
	 * @since 2.1.60
	 * @param int    $account_id Account id.
	 * @param string $generation Removed generation id.
	 * @return void
	 */
	public function retire_generation( int $account_id, string $generation ): void {
		$this->query( $this->db->prepare( "UPDATE %i SET kind = 'retired' WHERE account_id = %d AND kind = 'generation' AND owner = '' AND ref = %s", $this->table, $account_id, $generation ) );
	}

	/**
	 * Folds one page of retired membership into the current rows and deletes the copied evidence.
	 *
	 * @internal
	 * @since 2.1.60
	 * @param int    $account_id Account id.
	 * @param string $generation Retired generation id.
	 * @return void
	 */
	public function prune_generation( int $account_id, string $generation ): void {
		$offers = $this->column(
			$this->db->prepare(
				"SELECT ref FROM %i WHERE account_id = %d AND kind = 'offer' AND owner = %s ORDER BY ref LIMIT 1000",
				$this->table,
				$account_id,
				$generation
			)
		);
		if ( [] !== $offers ) {
			$last = end( $offers );
			// Reads see either the original evidence or the folded value, including after a worker crash.
			$this->query(
				$this->db->prepare(
					"UPDATE %i AS membership
					STRAIGHT_JOIN %i AS item ON item.id = CAST(membership.ref AS UNSIGNED)
						AND item.account_id = membership.account_id AND item.offer_version = membership.stamp
					JOIN %i AS completed ON completed.account_id = membership.account_id AND completed.kind = 'served'
						AND completed.owner = '' AND completed.ref = membership.owner
					SET item.first_served_at = completed.stamp
					WHERE membership.account_id = %d AND membership.kind = 'offer' AND membership.owner = %s AND membership.ref <= %s
						AND completed.stamp > 0 AND (item.first_served_at = 0 OR item.first_served_at > completed.stamp)",
					$this->table,
					$this->items,
					$this->table,
					$account_id,
					$generation,
					$last
				)
			);
			$this->query( $this->db->prepare( "DELETE FROM %i WHERE account_id = %d AND kind = 'offer' AND owner = %s AND ref <= %s", $this->table, $account_id, $generation, $last ) );
		}

		$assets = $this->query( $this->db->prepare( "DELETE FROM %i WHERE account_id = %d AND kind = 'build' AND owner = %s LIMIT 1000", $this->table, $account_id, $generation ) );
		if ( count( $offers ) === 1000 || $assets === 1000 ) {
			$remaining = $this->column( $this->db->prepare( "SELECT ref FROM %i WHERE account_id = %d AND kind IN ('offer', 'build') AND owner = %s LIMIT 1", $this->table, $account_id, $generation ) );
			if ( [] !== $remaining ) {
				return;
			}
		}
		$this->query( $this->db->prepare( "DELETE FROM %i WHERE account_id = %d AND kind IN ('served', 'retired') AND owner = '' AND ref = %s", $this->table, $account_id, $generation ) );
	}

	/**
	 * Drops expired references after the underlying asset has been removed.
	 *
	 * @since 2.1.59
	 * @param int    $account_id Account id.
	 * @param string $kind       Reference kind.
	 * @param string $ref        Reference id.
	 * @return void
	 */
	public function forget( int $account_id, string $kind, string $ref ): void {
		$this->query( $this->db->prepare( "DELETE FROM %i WHERE account_id = %d AND kind = %s AND owner = '' AND ref = %s", $this->table, $account_id, $kind, $ref ) );
	}

	/**
	 * Drops superseded snapshot revisions in bounded batches.
	 *
	 * @since 2.1.59
	 * @param int $account_id Account id.
	 * @return void
	 */
	public function prune_snapshots( int $account_id ): void {
		$this->query(
			$this->db->prepare(
				"DELETE FROM %i WHERE account_id = %d AND kind IN ('attachment', 'snapshot')
				AND NOT EXISTS (SELECT 1 FROM %i AS s WHERE s.account_id = %d AND s.asset_revision = %i.owner AND s.item <> '')
				LIMIT 1000",
				$this->table,
				$account_id,
				$this->items,
				$account_id,
				$this->table
			)
		);
	}

	/**
	 * Drops account references in an erasure batch after revocation.
	 *
	 * @since 2.1.59
	 * @param int $account_id Account id.
	 * @param int $limit      Batch size.
	 * @return int
	 */
	public function erase( int $account_id, int $limit ): int {
		return $this->query( $this->db->prepare( 'DELETE FROM %i WHERE account_id = %d LIMIT %d', $this->table, $account_id, $limit ) );
	}

	/** @param string[] $refs Reference ids. */
	private function write( int $account_id, string $kind, string $owner, array $refs, int $stamp ): void {
		if ( [] === $refs ) {
			return;
		}

		$values = implode( ', ', array_fill( 0, count( $refs ), '(%d, %s, %s, %s, %d)' ) );
		$args   = [ $this->table ];
		foreach ( $refs as $ref ) {
			array_push( $args, $account_id, $kind, $owner, $ref, $stamp );
		}

		$this->query( $this->db->prepare( "INSERT INTO %i (account_id, kind, owner, ref, stamp) VALUES {$values} ON DUPLICATE KEY UPDATE stamp = GREATEST(stamp, VALUES(stamp))", $args ) );
	}

	private function query( string $sql ): int {
		$result = $this->db->query( $sql );
		if ( false === $result ) {
			throw new Persistence_Exception( 'Could not write the catalogue references.' );
		}
		return (int) $result;
	}

	/** @return string[] */
	private function column( string $sql ): array {
		$result = $this->db->get_col( $sql );
		if ( '' !== $this->db->last_error ) {
			throw new Persistence_Exception( 'Could not read the catalogue references.' );
		}
		return $result;
	}

	private function scalar( string $sql ): ?string {
		$result = $this->db->get_var( $sql );
		if ( '' !== $this->db->last_error ) {
			throw new Persistence_Exception( 'Could not read the catalogue asset reference clock.' );
		}
		return $result;
	}

	// phpcs:enable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL
}
