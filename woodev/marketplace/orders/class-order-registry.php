<?php
/**
 * The remote-order registry.
 *
 * @package Woodev\Framework\Marketplace
 */

namespace Woodev\Framework\Marketplace\Orders;

use Woodev\Framework\Marketplace\Data\Persistence_Exception;
use Woodev\Framework\Marketplace\Ledger\Account_Rows;
defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the postings table (spec 3.1): one row per remote order group, keyed by `(account_id, external_key)`,
 * where the key is the group key (Ozon: the posting number; Wildberries: the cart id).
 *
 * The row is the durable identity reservation behind the order writer. Its existence says nothing about who may create the
 * WooCommerce order: the holder of the row's claim does (spec 3.5). Every write after the reservation carries the claim token,
 * so a writer whose claim expired and was taken over changes nothing.
 *
 * @since 2.0.29
 */
final class Order_Registry {
	use \Woodev\Framework\Marketplace\Ledger\Claimable;

	/**
	 * Seconds a writer's claim lasts (spec 5.5 step 3).
	 */
	public const CLAIM_TTL = 120;

	/**
	 * Prefix for the connection lock named after the claim token.
	 */
	private const CLAIM_LOCK_PREFIX = 'woodev_mp_posting_';

	/**
	 * Database.
	 *
	 * @var \wpdb
	 */
	private $db;

	/**
	 * Full table name.
	 *
	 * @var string
	 */
	private $table;

	/**
	 * Clock: returns the Unix time.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Creates the registry.
	 *
	 * @since 2.0.29
	 *
	 * @param \wpdb         $db    Database.
	 * @param string        $table Full name of the postings table.
	 * @param callable|null $clock Returns the Unix time; the system clock when null.
	 */
	public function __construct( \wpdb $db, string $table, ?callable $clock = null ) {
		$this->db    = $db;
		$this->table = $table;
		$this->clock = $clock ?? static function (): int {
			return time();
		};
	}

	/**
	 * Deletes a batch of an account's postings. WooCommerce orders are not touched.
	 *
	 * @since 2.1.5
	 *
	 * @param int $account_id Account id.
	 * @param int $limit      Most rows to delete in this call.
	 * @return int Rows deleted; 0 when the account has none left.
	 */
	public function delete_account( int $account_id, int $limit ): int {
		return Account_Rows::delete( $this->db, $this->table, $account_id, $limit );
	}

	/**
	 * Counts an account's postings.
	 *
	 * @since 2.1.5
	 *
	 * @param int $account_id Account id.
	 * @return int
	 */
	public function count_for_account( int $account_id ): int {
		return Account_Rows::count( $this->db, $this->table, $account_id );
	}

	/**
	 * Counts an account's postings that have no WooCommerce order and still hold stock taken from the shop (a line with a
	 * positive `qty_applied`): their rows are the only record that gives those units back on a cancellation. The account's
	 * current switches play no part: an order accounted this way stays so after order creation is switched on.
	 *
	 * @since 2.1.38
	 *
	 * @param int $account_id Account id.
	 * @return int
	 * @throws \RuntimeException When the database refused the read, which must not be taken for «none».
	 */
	public function count_holding_stock_without_order( int $account_id ): int {
		$positive = [];

		// The lines are JSON this class writes; a positive quantity starts with a non-zero digit.
		foreach ( range( 1, 9 ) as $digit ) {
			$positive[] = '%"qty_applied":' . $digit . '%';
		}

		$count = $this->db->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One placeholder per digit.
			$this->db->prepare(
				'SELECT COUNT(*) FROM %i WHERE account_id = %d AND wc_order_id IS NULL AND (' . implode( ' OR ', array_fill( 0, count( $positive ), '`lines` LIKE %s' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only placeholders are concatenated.
				array_merge( [ $this->table, $account_id ], $positive )
			)
		);

		if ( '' !== (string) $this->db->last_error ) {
			throw new Persistence_Exception( 'The postings could not be counted: ' . $this->db->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		return (int) $count;
	}

	/**
	 * Lists a batch of an account's postings with the WooCommerce order each one became, for a deletion that has work to do on the
	 * orders before it removes the rows ({@see self::delete_postings()}).
	 *
	 * @since 2.1.29
	 *
	 * @param int $account_id Account id.
	 * @param int $limit      Most rows to return.
	 * @return array<string,int> WooCommerce order id by group key; 0 for a posting without an order. Empty only when none is left.
	 * @throws \RuntimeException When the database refused the read, which must not be taken for «none left».
	 */
	public function batch_of_account( int $account_id, int $limit ): array {
		$rows = $this->db->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The deletion reads what is left.
			$this->db->prepare( 'SELECT external_key, wc_order_id FROM %i WHERE account_id = %d ORDER BY external_key LIMIT %d', $this->table, $account_id, max( 1, $limit ) ),
			'ARRAY_A'
		);

		// A failed read answers with no rows too; only the error tells them apart.
		if ( '' !== (string) $this->db->last_error ) {
			throw new Persistence_Exception( 'The postings could not be read: ' . $this->db->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		$batch = [];

		foreach ( (array) $rows as $row ) {
			$batch[ (string) $row['external_key'] ] = (int) $row['wc_order_id'];
		}

		return $batch;
	}

	/**
	 * Deletes some of an account's postings. WooCommerce orders are not touched.
	 *
	 * @since 2.1.29
	 *
	 * @param int      $account_id Account id.
	 * @param string[] $keys       Group keys.
	 * @return int Rows deleted.
	 * @throws \RuntimeException When the database refused the deletion.
	 */
	public function delete_postings( int $account_id, array $keys ): int {
		if ( [] === $keys ) {
			return 0;
		}

		$deleted = $this->db->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One placeholder per key.
			$this->db->prepare(
				'DELETE FROM %i WHERE account_id = %d AND external_key IN (' . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only placeholders are concatenated.
				array_merge( [ $this->table, $account_id ], array_map( 'strval', array_values( $keys ) ) )
			)
		);

		if ( false === $deleted ) {
			throw new Persistence_Exception( 'The postings could not be deleted: ' . $this->db->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		return (int) $deleted;
	}

	/**
	 * Reserves the row of a group: inserts it unless it exists. Two writers that reserve at once end with one row.
	 *
	 * @since 2.0.29
	 *
	 * @param int    $account_id Account id.
	 * @param string $key        Group key.
	 * @return void
	 * @throws \RuntimeException When the database refuses the insert.
	 */
	public function reserve( int $account_id, string $key ): void {
		$changed = $this->db->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared here; the registry is our own table.
			$this->db->prepare(
				'INSERT IGNORE INTO %i (account_id, external_key, first_seen_at) VALUES (%d, %s, %s)',
				$this->table,
				$account_id,
				$key,
				$this->claim_clock( 0 )
			)
		);

		if ( false === $changed ) {
			throw new Persistence_Exception( 'The order registry row could not be reserved: ' . $this->db->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}
	}

	/**
	 * Claims a group's row for one writer.
	 *
	 * @since 2.0.29
	 *
	 * @param int    $account_id Account id.
	 * @param string $key        Group key.
	 * @return string|null The token, or null when another writer holds the row.
	 */
	public function claim( int $account_id, string $key ): ?string {
		return $this->acquire( $this->table, self::key( $account_id, $key ), self::CLAIM_TTL, self::CLAIM_LOCK_PREFIX );
	}

	/**
	 * Pins the posting claim across a versioned save. All its SQL, including cleanup,
	 * runs under the order store's replay fence on the same connection.
	 *
	 * @since 2.1.61
	 *
	 * @param int                                           $account_id Account id.
	 * @param string                                        $key        Group key.
	 * @param Versioned_Order_Store                         $store      Store that fences database replays.
	 * @param callable(string, callable(): bool): \WC_Order $write     Receives the claim token and a check for lock ownership.
	 * @return \WC_Order
	 * @throws Order_Claim_Exception When the claim cannot be acquired or pinned.
	 */
	public function with_versioned_claim( int $account_id, string $key, Versioned_Order_Store $store, callable $write ): \WC_Order {
		return $store->with_write_fence(
			$this->db,
			$key,
			function () use ( $account_id, $key, $write ): \WC_Order {
				$this->reserve( $account_id, $key );
				$token = $this->claim( $account_id, $key );
				if ( null === $token ) {
					throw Order_Claim_Exception::busy( $key ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
				}

				$name = self::CLAIM_LOCK_PREFIX . $token;

				try {
					if ( '1' !== (string) $this->db->get_var( $this->db->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) || ! $this->holds_claim( $account_id, $key, $token ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Connection lock, not data.
						throw Order_Claim_Exception::busy( $key ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
					}

					$order = $write(
						$token,
						function () use ( $name ): bool {
							return '1' === (string) $this->db->get_var( $this->db->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Connection lock, not data.
						}
					);
				} catch ( \Throwable $failure ) {
					try {
						$this->release_versioned_claim( $account_id, $key, $token );
					} catch ( \Throwable $cleanup_failure ) {
						// A disconnected session loses the lock. The lease expires if its row cannot be released.
					}

					throw $failure;
				}

				$this->release_versioned_claim( $account_id, $key, $token );

				return $order;
			}
		);
	}

	/**
	 * Releases both the connection lock and the registry lease of a versioned write.
	 *
	 * @param int    $account_id Account id.
	 * @param string $key        Group key.
	 * @param string $token      Claim token.
	 * @return void
	 */
	private function release_versioned_claim( int $account_id, string $key, string $token ): void {
		if ( ! ( $this->db->__get( 'dbh' ) instanceof \mysqli ) ) {
			// A failed connection attempt already freed the named lock. The durable lease can expire.
			return;
		}

		try {
			$this->db->query( $this->db->prepare( 'SELECT RELEASE_LOCK(%s)', self::CLAIM_LOCK_PREFIX . $token ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Releases the connection lock.
		} finally {
			$this->release_claim( $account_id, $key, $token );
		}
	}

	/**
	 * Tells whether a token still owns the row (spec 3.5 rule 2: asked right before a side effect).
	 *
	 * @since 2.0.29
	 *
	 * @param int    $account_id Account id.
	 * @param string $key        Group key.
	 * @param string $token      Claim token.
	 * @return bool
	 */
	public function holds_claim( int $account_id, string $key, string $token ): bool {
		return $this->holds( $this->table, self::key( $account_id, $key ), $token );
	}

	/**
	 * Releases a claim; a writer that no longer holds it changes nothing.
	 *
	 * @since 2.0.29
	 *
	 * @param int    $account_id Account id.
	 * @param string $key        Group key.
	 * @param string $token      Claim token.
	 * @return void
	 */
	public function release_claim( int $account_id, string $key, string $token ): void {
		$this->release( $this->table, self::key( $account_id, $key ), $token );
	}

	/**
	 * Reads a row.
	 *
	 * @since 2.0.29
	 *
	 * @param int    $account_id Account id.
	 * @param string $key        Group key.
	 * @return array{wc_order_id:int|null,members:array<string,mixed>,status_raw:string,is_terminal:bool,lines:array<int,array<string,mixed>>,baseline:bool,snapshot_version:?string}|null
	 * @throws \RuntimeException When the database refused the read, which must not be taken for «no row» (since 2.1.30).
	 */
	public function find( int $account_id, string $key ): ?array {
		$row = $this->db->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A claimed row must be read fresh.
			$this->db->prepare( 'SELECT wc_order_id, members, status_raw, is_terminal, `lines`, baseline, snapshot_version FROM %i WHERE account_id = %d AND external_key = %s', $this->table, $account_id, $key ),
			'ARRAY_A'
		);

		// A failed read answers with no row too; only the error tells them apart.
		if ( '' !== (string) $this->db->last_error ) {
			throw new Persistence_Exception( 'The order registry row could not be read: ' . $this->db->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not HTML output.
		}

		if ( ! is_array( $row ) ) {
			return null;
		}

		return [
			'wc_order_id' => null === $row['wc_order_id'] ? null : (int) $row['wc_order_id'],
			'members'     => self::decode( $row['members'] ),
			'status_raw'  => (string) $row['status_raw'],
			'is_terminal' => 1 === (int) $row['is_terminal'],
			'lines'       => array_values( self::decode( $row['lines'] ) ),
			'baseline'    => 1 === (int) $row['baseline'],
			'snapshot_version' => '' === (string) $row['snapshot_version'] ? null : (string) $row['snapshot_version'],
		];
	}

	/**
	 * Reads the marketplace's own status of the posting a WooCommerce order was made from.
	 *
	 * @since 2.1.13
	 *
	 * @param int $order_id WooCommerce order id.
	 * @return string The status as stored; empty when no posting is registered for the order.
	 */
	public function status_of_order( int $order_id ): string {
		$status = $this->db->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The order screen shows the current status.
			$this->db->prepare( 'SELECT status_raw FROM %i WHERE wc_order_id = %d LIMIT 1', $this->table, $order_id )
		);

		return null === $status ? '' : (string) $status;
	}

	/**
	 * Reads what the order screen needs of the posting of a WooCommerce order: its account, its status and whether it is finished.
	 *
	 * @since 2.1.13
	 *
	 * @param int $order_id WooCommerce order id.
	 * @return array{account_id:int,external_key:string,status_raw:string,is_terminal:bool}|null Null when no posting is registered for the order.
	 */
	public function posting_of_order( int $order_id ): ?array {
		$row = $this->db->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The order screen shows the current posting.
			$this->db->prepare( 'SELECT account_id, external_key, status_raw, is_terminal FROM %i WHERE wc_order_id = %d LIMIT 1', $this->table, $order_id ),
			'ARRAY_A'
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		return [
			'account_id'   => (int) $row['account_id'],
			'external_key' => (string) $row['external_key'],
			'status_raw'   => (string) $row['status_raw'],
			'is_terminal'  => 1 === (int) $row['is_terminal'],
		];
	}

	/**
	 * Lists the WooCommerce orders an account's postings were made into: what the orders list filters a cabinet by.
	 *
	 * @since 2.1.16
	 *
	 * @param int $account_id Account id.
	 * @return int[] WooCommerce order ids; empty when the account has no order.
	 */
	public function order_ids_of_account( int $account_id ): array {
		$ids = $this->db->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The orders list filters by the current registry.
			$this->db->prepare( 'SELECT DISTINCT wc_order_id FROM %i WHERE account_id = %d AND wc_order_id > 0', $this->table, $account_id )
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Registers the WooCommerce order of a group: succeeds only for the claim holder and only while no order is registered.
	 *
	 * @since 2.0.29
	 *
	 * @param int    $account_id Account id.
	 * @param string $key        Group key.
	 * @param string $token      Claim token.
	 * @param int    $order_id   WooCommerce order id.
	 * @param bool   $locked     True when the versioned writer pinned the claim to its connection.
	 * @return bool False when the claim was lost or another writer registered an order first.
	 */
	public function attach_order( int $account_id, string $key, string $token, int $order_id, bool $locked = false ): bool {
		$fence   = $locked ? 'IS_USED_LOCK(%s) = CONNECTION_ID()' : 'claim_until > %s';
		$changed = $this->db->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Only fixed fragments and placeholders are concatenated.
			$this->db->prepare(
				'UPDATE %i SET wc_order_id = %d WHERE account_id = %d AND external_key = %s AND wc_order_id IS NULL AND claim_token = %s AND ' . $fence,
				$this->table,
				$order_id,
				$account_id,
				$key,
				$token,
				$locked ? self::CLAIM_LOCK_PREFIX . $token : $this->claim_clock( 0 )
			)
		);

		return 1 === $changed;
	}

	/**
	 * Records the state of the last refresh, fenced by the claim (spec 3.5 rule 1).
	 *
	 * The lines keep the quantity each one already took from stock (`qty_applied`, written only by the registry-only accounting
	 * of spec 5.3); this write replaces only what the marketplace says (`qty_seen`).
	 * A versioned record runs inside with_versioned_claim() and advances the stored version, so zero changed rows indicate loss of the fence.
	 *
	 * @since 2.0.29
	 *
	 * @param int                                                                    $account_id       Account id.
	 * @param string                                                                 $key              Group key.
	 * @param string                                                                 $token            Claim token.
	 * @param string                                                                 $status_raw       Marketplace status.
	 * @param bool                                                                   $is_terminal      Whether the order will not change any more.
	 * @param array<int,array{offer_id:string,sku:string,qty_seen:int,unit?:string}> $lines            Lines as the marketplace sent them; a grouped order's line carries the member (unit) it belongs to (since 2.1.30).
	 * @param array<string,mixed>|null                                               $members          Member snapshots of a grouped order; null for one-member orders.
	 * @param string|null                                                            $processing_since GMT `Y-m-d H:i:s` the marketplace says the order entered processing ({@see Order_DTO::processing_since()}); null leaves what the row already holds (since 2.1.17).
	 * @param string                                                                 $scheme           Delivery scheme of the order ({@see Order_DTO::scheme()}); '' leaves what the row already holds (since 2.1.29).
	 * @param \DateTimeImmutable|null                                                $snapshot_version Accepted single-order version, or null to leave it untouched (since 2.1.61).
	 * @return bool False when the claim was lost.
	 * @throws \RuntimeException When the database refused the row's read or the write (never read as «claim lost»).
	 */
	public function record( int $account_id, string $key, string $token, string $status_raw, bool $is_terminal, array $lines, ?array $members, ?string $processing_since = null, string $scheme = '', ?\DateTimeImmutable $snapshot_version = null ): bool {
		$row    = $this->find( $account_id, $key );
		$merged = self::merge_lines( null === $row ? [] : $row['lines'], $lines );
		return $this->write_if_claimed(
			$this->table,
			self::key( $account_id, $key ),
			$token,
			'status_raw = %s, is_terminal = %d, `lines` = %s, members = ' . ( null === $members ? 'NULL' : '%s' ) . ( null === $processing_since ? '' : ', processing_since = %s' ) . ( '' === $scheme ? '' : ', scheme = %s' ) . ( null === $snapshot_version ? '' : ', snapshot_version = %s' ) . ', refreshed_at = %s',
			array_merge(
				[ substr( $status_raw, 0, 32 ), $is_terminal ? 1 : 0, (string) json_encode( $merged ) ], // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The layer uses no WordPress function.
				null === $members ? [] : [ (string) json_encode( $members ) ], // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The layer uses no WordPress function.
				null === $processing_since ? [] : [ $processing_since ],
				'' === $scheme ? [] : [ $scheme ],
				null === $snapshot_version ? [] : [ $snapshot_version->format( 'Y-m-d\TH:i:s.uP' ) ],
				[ $this->claim_clock( 0 ) ]
			),
			null === $snapshot_version ? null : self::CLAIM_LOCK_PREFIX . $token
		);
	}

	/**
	 * Records what one line has taken from shop stock (spec 5.3 registry-only accounting), fenced by the claim. Written right after
	 * the stock write of that line, so a failure on a later line leaves this one accounted.
	 *
	 * @since 2.0.29
	 *
	 * @param int    $account_id  Account id.
	 * @param string $key         Group key.
	 * @param string $token       Claim token.
	 * @param string $line_key    Line identity, {@see self::line_identity()}.
	 * @param int    $qty_applied Units the line has taken from stock now.
	 * @return bool False when the claim was lost or the line is unknown.
	 * @throws \RuntimeException When the database refused the row's read or the write (never read as «claim lost»).
	 */
	public function apply_line( int $account_id, string $key, string $token, string $line_key, int $qty_applied ): bool {
		$row = $this->find( $account_id, $key );

		if ( null === $row ) {
			return false;
		}

		$lines = $row['lines'];
		$found = false;

		foreach ( $lines as $index => $line ) {
			if ( self::line_key( $line ) === $line_key ) {
				$lines[ $index ]['qty_applied'] = max( 0, $qty_applied );
				$found                          = true;
				break;
			}
		}

		if ( ! $found ) {
			return false;
		}

		return $this->write_if_claimed(
			$this->table,
			self::key( $account_id, $key ),
			$token,
			'`lines` = %s',
			[ (string) json_encode( array_values( $lines ) ) ] // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The layer uses no WordPress function.
		);
	}

	/**
	 * Marks a row as a cutover baseline (spec 5.3): what the group did to shop stock before the cutover was already mirrored there, so
	 * each line starts where the group stands without a stock write — `qty_applied = qty_seen` for a live or delivered group, 0 for a
	 * cancelled one. A later cancellation then gives a live group's units back once, and a finished group never moves stock.
	 *
	 * @since 2.0.29
	 *
	 * @param int    $account_id Account id.
	 * @param string $key        Group key.
	 * @param string $token      Claim token.
	 * @param bool   $cancelled  Whether the group is cancelled (its lines then take `qty_applied = 0`).
	 * @return bool False when the claim was lost.
	 * @throws \RuntimeException When the database refused the row's read or the write (never read as «claim lost»).
	 */
	public function mark_baseline( int $account_id, string $key, string $token, bool $cancelled ): bool {
		$row = $this->find( $account_id, $key );

		if ( null === $row ) {
			return false;
		}

		$lines = [];
		foreach ( $row['lines'] as $line ) {
			$line['qty_applied'] = $cancelled ? 0 : (int) ( $line['qty_seen'] ?? 0 );
			$lines[]             = $line;
		}

		return $this->write_if_claimed(
			$this->table,
			self::key( $account_id, $key ),
			$token,
			'baseline = 1, `lines` = %s',
			[ (string) json_encode( $lines ) ] // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The layer uses no WordPress function.
		);
	}

	/**
	 * Identity of a line inside a row, the one {@see self::apply_line()} takes.
	 *
	 * @since 2.0.29
	 *
	 * @param array<string,mixed> $line Line as {@see self::find()} returns it.
	 * @return string
	 */
	public static function line_identity( array $line ): string {
		return self::line_key( $line );
	}

	/**
	 * Lists the groups that are not finished, the longest unrefreshed first (spec 5.5 step 1b).
	 *
	 * @since 2.0.29
	 *
	 * @param int $account_id Account id.
	 * @param int $limit      Most keys to return.
	 * @return string[]
	 */
	public function open_keys( int $account_id, int $limit ): array {
		$rows = $this->db->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read fresh by the poller.
			$this->db->prepare(
				'SELECT external_key FROM %i WHERE account_id = %d AND is_terminal = 0 ORDER BY refreshed_at IS NOT NULL, refreshed_at ASC, external_key ASC LIMIT %d',
				$this->table,
				$account_id,
				max( 1, $limit )
			),
			'ARRAY_A'
		);

		return array_map(
			static function ( $row ): string {
				return (string) $row['external_key'];
			},
			(array) $rows
		);
	}

	/**
	 * Returns the recorded status of each known group among the keys.
	 *
	 * @since 2.0.29
	 *
	 * @param int      $account_id Account id.
	 * @param string[] $keys       Group keys.
	 * @return array<string,string> Key => recorded status; a key without a row is absent.
	 */
	public function statuses( int $account_id, array $keys ): array {
		if ( [] === $keys ) {
			return [];
		}

		$rows = $this->db->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One placeholder per key.
			$this->db->prepare(
				'SELECT external_key, status_raw FROM %i WHERE account_id = %d AND external_key IN (' . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only placeholders are concatenated.
				array_merge( [ $this->table, $account_id ], array_values( $keys ) )
			),
			'ARRAY_A'
		);

		$found = [];
		foreach ( (array) $rows as $row ) {
			$found[ (string) $row['external_key'] ] = (string) $row['status_raw'];
		}

		return $found;
	}

	/**
	 * Keeps each line's applied quantity when the marketplace sends the same line again.
	 *
	 * @param array<int,array<string,mixed>>                                         $stored   Lines in the row.
	 * @param array<int,array{offer_id:string,sku:string,qty_seen:int,unit?:string}> $incoming Lines of the refresh.
	 * @return array<int,array<string,mixed>>
	 */
	private static function merge_lines( array $stored, array $incoming ): array {
		$applied = [];
		foreach ( $stored as $line ) {
			$applied[ self::line_key( $line ) ] = (int) ( $line['qty_applied'] ?? 0 );
		}

		$merged = [];
		foreach ( $incoming as $line ) {
			$key = self::line_key( $line );

			$merged[] = self::with_unit(
				[
					'offer_id'    => (string) $line['offer_id'],
					'sku'         => (string) $line['sku'],
					'qty_seen'    => (int) $line['qty_seen'],
					'qty_applied' => $applied[ $key ] ?? 0,
				],
				$line
			);

			unset( $applied[ $key ] );
		}

		// A line the marketplace no longer sends but that took stock stays, so the restore of spec 5.3 still finds it.
		foreach ( $stored as $line ) {
			$key = self::line_key( $line );
			if ( isset( $applied[ $key ] ) && $applied[ $key ] > 0 ) {
				$merged[] = self::with_unit(
					[
						'offer_id'    => (string) ( $line['offer_id'] ?? '' ),
						'sku'         => (string) ( $line['sku'] ?? '' ),
						'qty_seen'    => 0,
						'qty_applied' => $applied[ $key ],
					],
					$line
				);
			}
		}

		return $merged;
	}

	/**
	 * Keeps the member a grouped line belongs to; a one-order posting's line gains nothing.
	 *
	 * @param array<string,mixed> $merged Line as merged.
	 * @param array<string,mixed> $source Line the unit is read from.
	 * @return array<string,mixed>
	 */
	private static function with_unit( array $merged, array $source ): array {
		if ( isset( $source['unit'] ) ) {
			$merged['unit'] = (string) $source['unit'];
		}

		return $merged;
	}

	/**
	 * Identity of a line inside a row. A line of a grouped order carries the member (unit) it belongs to, so two equal units of
	 * one cart are two lines; a one-order posting's line has no unit and keeps the identity it always had.
	 *
	 * @param array<string,mixed> $line Line.
	 * @return string
	 */
	private static function line_key( array $line ): string {
		$unit = (string) ( $line['unit'] ?? '' );

		return ( '' === $unit ? '' : $unit . '|' ) . (string) ( $line['sku'] ?? '' ) . '|' . (string) ( $line['offer_id'] ?? '' );
	}

	/**
	 * Decodes a JSON column.
	 *
	 * @param mixed $value Column value.
	 * @return array<mixed>
	 */
	private static function decode( $value ): array {
		$decoded = is_string( $value ) && '' !== $value ? json_decode( $value, true ) : null;

		return is_array( $decoded ) ? $decoded : [];
	}

	/**
	 * Key map of a row.
	 *
	 * @param int    $account_id Account id.
	 * @param string $key        Group key.
	 * @return array<string,mixed>
	 */
	private static function key( int $account_id, string $key ): array {
		return [
			'account_id'   => $account_id,
			'external_key' => $key,
		];
	}

	/**
	 * Returns the database.
	 *
	 * @since 2.0.29
	 *
	 * @return \wpdb
	 */
	protected function claim_db(): \wpdb {
		return $this->db;
	}

	/**
	 * Returns the current Unix time.
	 *
	 * @since 2.0.29
	 *
	 * @return int
	 */
	protected function claim_now(): int {
		return (int) call_user_func( $this->clock );
	}
}
